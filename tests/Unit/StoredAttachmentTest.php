<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Encryption\Encrypter;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\ToolDefinition;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\LaravelAttachmentStore;
use Prism\HumanPlus\Tools\HumanPlusToolset;
use Prism\HumanPlus\Tools\SurfaceTool;

/*
 * The relay token needs 16 characters without the white space around it. Earlier versions counted that white space,
 * so an attachment they stored can hold a token this version refuses. It says so, and leaves the stored row as it is.
 */

const STORED_ID = 'surface_0123456789abcdef01234567';

/** Every field as 0.6.0 stored it, with this token. */
function storedRow(#[SensitiveParameter] string $token): array
{
    return [
        'id' => STORED_ID, 'owner' => 'session:one', 'relay' => 'https://relay.example.test', 'session' => 'demo_001',
        'token' => $token, 'allow_insecure_loopback' => false, 'surface' => 'sheet:budget', 'application' => 'Budget',
        'participant_id' => 'agent:prism', 'participant_name' => 'Prism', 'participant_color' => '#7c3aed',
        'client' => 'php_0123456789abcdef', 'generation' => 4, 'state' => 'attached',
        'revision' => ['token' => 'rev-7', 'observed_from' => 'sheet_read'],
        'conflict_detection' => 'enforced', 'change_feed' => 'attributed',
    ];
}

/** @return array{0: LaravelAttachmentStore, 1: Repository, 2: Encrypter, 3: string} the store, what is behind it, and the row as written */
function storeWith(#[SensitiveParameter] string $token): array
{
    $cache = new Repository(new ArrayStore);
    $encrypter = new Encrypter(str_repeat('k', 32), 'aes-256-cbc');
    $row = $encrypter->encrypt(json_encode(storedRow($token), JSON_THROW_ON_ERROR), serialize: false);
    $cache->put('prism-human-plus:'.STORED_ID, $row, 60);
    $factory = new class($cache) implements Factory
    {
        public function __construct(private Repository $cache) {}

        public function store($name = null): Repository
        {
            return $this->cache;
        }
    };

    return [new LaravelAttachmentStore($factory, $encrypter), $cache, $encrypter, $row];
}

/** A relay that must not be reached. It counts what it is asked. */
function countingRelay(): RelayTransport
{
    return new class implements RelayTransport
    {
        public int $asked = 0;

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            $this->asked++;

            return [];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void
        {
            $this->asked++;
        }

        public function detach(SurfaceAttachment $attachment): void
        {
            $this->asked++;
        }
    };
}

function managerFor(LaravelAttachmentStore $store, RelayTransport $relay): HumanPlusManager
{
    return new HumanPlusManager($relay, $store, TrustPolicy::allowing(['sheet_write']), new ResultGuard);
}

dataset('tokens too short without white space', [
    '15 characters and a line break' => [str_repeat('t', 15)."\n"],
    '15 characters with a space on both sides' => [' '.str_repeat('t', 15).' '],
    'white space only' => [str_repeat(' ', 16)],
    'line breaks only' => [str_repeat("\r\n", 8)],
]);

it('refuses an invitation whose token has fewer than 16 characters without white space', function (string $token): void {
    expect(fn () => new SurfaceInvitation('https://relay.example.test', 'demo_001', $token, 'sheet:budget', 'Budget'))
        ->toThrow(InvalidArgumentException::class, 'it needs 16 characters without the white space around it');
})->with('tokens too short without white space');

it('accepts 16 characters with white space around them', function (string $token): void {
    expect((new SurfaceInvitation('https://relay.example.test', 'demo_001', $token, 'sheet:budget', 'Budget'))->token)->toBe(str_repeat('t', 16));
})->with(['a line break after them' => [str_repeat('t', 16)."\n"], 'a space before them' => [' '.str_repeat('t', 16)], 'nothing' => [str_repeat('t', 16)]]);

it('says to attach again when a stored token is too short, and changes nothing', function (string $token): void {
    [$store, $cache, $encrypter, $row] = storeWith($token);
    $relay = countingRelay();
    $manager = managerFor($store, $relay);

    foreach ([
        fn () => $store->get(STORED_ID),
        fn () => $manager->status('session:one', STORED_ID),
        fn () => $manager->tools('session:one', STORED_ID),
        fn () => $manager->call('session:one', STORED_ID, 'sheet_write', []),
        fn () => $manager->detach('session:one', STORED_ID),
    ] as $use) {
        expect($use)->toThrow(HumanPlusException::class, 'Attach the surface again.');
    }

    expect($cache->get('prism-human-plus:'.STORED_ID))->toBe($row)
        ->and(json_decode((string) $encrypter->decrypt($row, false), true))->toBe(storedRow($token))
        ->and($relay->asked)->toBe(0);
})->with('tokens too short without white space');

it('does not run a tool that waited for approval, and says why', function (string $token): void {
    [$store] = storeWith($token);
    $relay = countingRelay();
    $manager = managerFor($store, $relay);
    $waiting = new SurfaceTool($manager, 'session:one', STORED_ID, new ToolDefinition('sheet_write', 'Writes.', []), true);

    expect(fn () => (new HumanPlusToolset($manager))->forAttachment('session:one', STORED_ID, ['sheet_write']))
        ->toThrow(HumanPlusException::class, 'Attach the surface again.')
        ->and(fn () => $waiting())->toThrow(HumanPlusException::class, 'Attach the surface again.')
        ->and($relay->asked)->toBe(0);
})->with('tokens too short without white space');

it('does not show the stored token in that error', function (): void {
    [$store] = storeWith("fifteen-chars-x\n");
    $failure = null;
    try {
        $store->get(STORED_ID);
    } catch (HumanPlusException $e) {
        $failure = $e;
    }

    expect($failure)->not->toBeNull()
        ->and((string) $failure)->not->toContain('fifteen-chars')
        ->and($failure?->getPrevious())->toBeNull();
});

it('reads everything else of a stored attachment unchanged when its token is long enough', function (string $token): void {
    [$store, $cache, $encrypter] = storeWith($token);
    $attachment = $store->get(STORED_ID);
    assert($attachment instanceof SurfaceAttachment);
    $store->put($attachment, 4);

    expect($attachment->invitation->token)->toBe(str_repeat('t', 16))
        ->and(json_decode((string) $encrypter->decrypt($cache->get('prism-human-plus:'.STORED_ID), false), true))
        ->toBe(storedRow(str_repeat('t', 16)))
        ->and($store->get(STORED_ID))->toEqual($attachment);
})->with(['no white space' => [str_repeat('t', 16)], 'a line break after it' => [str_repeat('t', 16)."\n"], 'a space before it' => [' '.str_repeat('t', 16)]]);
