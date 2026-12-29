<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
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
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismServiceProvider;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

uses(TestCase::class);

/*
 * An attachment whose stored token is too short can no longer be read. Attaching the surface again works, and a tool
 * that waited for approval runs through the new attachment: once when it is approved again, and never by itself.
 */

const UNREADABLE_ID = 'surface_0123456789abcdef01234567';

const SHEET_WRITE = ['name' => 'sheet_write', 'description' => 'Writes a cell.', 'inputSchema' => ['type' => 'object', 'properties' => ['cell' => ['type' => 'string']], 'required' => ['cell']]];

beforeEach(function (): void {
    $this->app->register(PrismServiceProvider::class);
    config(['prism.providers.anthropic.api_key' => 'fake-key']);
    Http::preventStrayRequests();

    $this->cache = new Repository(new ArrayStore);
    $encrypter = new Encrypter(str_repeat('k', 32), 'aes-256-cbc');
    $this->store = new LaravelAttachmentStore(new class($this->cache) implements Factory
    {
        public function __construct(private Repository $cache) {}

        public function store($name = null): Repository
        {
            return $this->cache;
        }
    }, $encrypter);
    $this->row = $encrypter->encrypt(json_encode([
        'id' => UNREADABLE_ID, 'owner' => 'session:one', 'relay' => 'https://relay.example.test', 'session' => 'demo_001',
        'token' => str_repeat('t', 15)."\n", 'allow_insecure_loopback' => false, 'surface' => 'sheet:budget', 'application' => 'Budget',
        'participant_id' => 'agent:prism', 'participant_name' => 'Prism', 'participant_color' => '#7c3aed',
        'client' => 'php_0123456789abcdef', 'generation' => 0, 'state' => 'attached',
    ], JSON_THROW_ON_ERROR), serialize: false);
    $this->cache->put('prism-human-plus:'.UNREADABLE_ID, $this->row, 60);

    $this->relay = new class implements RelayTransport
    {
        /** @var list<array{0: string, 1: array<string, mixed>}> the attachment and the arguments of every tool call that arrived */
        public array $ran = [];

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            if ($frame['method'] === 'tools/call') {
                $this->ran[] = [$attachment->id, $frame['params']['arguments']];
            }

            return ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => match ($frame['method']) {
                'initialize' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'serverInfo' => ['name' => 'surface', 'version' => '1']],
                'tools/list' => ['tools' => [SHEET_WRITE]],
                default => ['content' => [['type' => 'text', 'text' => 'written']], 'isError' => false],
            }];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };
    $this->manager = new HumanPlusManager($this->relay, $this->store, TrustPolicy::allowing(['sheet_write']), new ResultGuard);
});

function newInvitation(): SurfaceInvitation
{
    return new SurfaceInvitation('https://relay.example.test', 'demo_001', str_repeat('n', 32), 'sheet:budget', 'Budget');
}

it('attaches the surface again next to an attachment that can no longer be read', function (): void {
    expect(fn () => $this->manager->status('session:one', UNREADABLE_ID))->toThrow(HumanPlusException::class, 'Attach the surface again.');

    $again = $this->manager->attach('session:one', newInvitation(), new Participant('agent:prism', 'Prism', '#7c3aed'));

    expect($this->manager->tools('session:one', $again->id))->toHaveCount(1)
        ->and($this->relay->ran)->toBe([])
        ->and($this->manager->call('session:one', $again->id, 'sheet_write', ['cell' => 'A1']))->toContain('written')
        ->and($this->relay->ran)->toBe([[$again->id, ['cell' => 'A1']]])
        ->and($this->cache->get('prism-human-plus:'.UNREADABLE_ID))->toBe($this->row);
});

it('stores a new attachment over one that can no longer be read', function (): void {
    expect(fn () => $this->store->get(UNREADABLE_ID))->toThrow(HumanPlusException::class, 'Attach the surface again.');

    $this->store->put(new SurfaceAttachment(UNREADABLE_ID, 'session:one', newInvitation(), new Participant('agent:prism', 'Prism', '#7c3aed'), 'php_worker_1'));

    expect($this->manager->status('session:one', UNREADABLE_ID)->invitation->token)->toBe(str_repeat('n', 32))
        ->and($this->manager->call('session:one', UNREADABLE_ID, 'sheet_write', ['cell' => 'A1']))->toContain('written')
        ->and($this->relay->ran)->toBe([[UNREADABLE_ID, ['cell' => 'A1']]]);
});

it('runs a tool that waited for approval once when it is approved again, and never by itself', function (): void {
    $answer = fn (array $content, string $stop): array => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'fake-model', 'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $text = $answer([['type' => 'text', 'text' => 'ok']], 'end_turn');
    Http::fakeSequence()
        ->push($answer([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'sheet_write', 'input' => ['cell' => 'A1']]], 'tool_use'))
        ->push($text)->push($text)->push($text);
    $ask = fn (array $tools, array $messages): Response => Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withTools($tools)->withMessages($messages)->asText();
    $lastRequest = fn (): string => (string) Http::recorded()->last()[0]->body();

    $before = new SurfaceTool($this->manager, 'session:one', UNREADABLE_ID, ToolDefinition::from(SHEET_WRITE), true);
    $question = new UserMessage('Write A1.');
    $step = $ask([$before], [$question])->steps->last();
    // Not taken from the response's messages: the oldest supported Prism leaves the approval request out there.
    $messages = [$question, new AssistantMessage($step->text, $step->toolCalls, [], $step->toolApprovalRequests)];
    $approved = [...$messages, new ToolResultMessage([], [new ToolApprovalResponse($step->toolApprovalRequests[0]->approvalId, approved: true)])];
    expect($this->relay->ran)->toBe([]);

    $ask([$before], $approved);
    expect($this->relay->ran)->toBe([])->and($lastRequest())->toContain('the tool failed and gave no result');

    $again = $this->manager->attach('session:one', newInvitation(), new Participant('agent:prism', 'Prism', '#7c3aed'));
    $tools = (new HumanPlusToolset($this->manager))->forAttachment('session:one', $again->id, ['sheet_write']);
    $ask($tools, $messages);
    expect($this->relay->ran)->toBe([])->and($lastRequest())->toContain('No approval response provided');

    $ask($tools, $approved);
    expect($this->relay->ran)->toBe([[$again->id, ['cell' => 'A1']]])->and($lastRequest())->toContain('written');
});
