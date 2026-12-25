<?php

declare(strict_types=1);

use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\InMemoryAttachmentStore;
use Prism\HumanPlus\Transport\RelayEndpoint;

/*
 * Three points on which the PHP, TypeScript and Python packages gave different answers. The rows are the same in
 * all three. In MCP an error is an object, and so are the arguments of a call.
 */

/**
 * One call of a surface tool.
 *
 * @param  array<string, mixed>  $answer  the members of the surface's answer to it, without `id`
 * @param  array<string, mixed>  $arguments
 * @return array{got: string|null, sent: string} what the caller got, and the params as they go over the wire
 */
function calledWith(array $answer, array $arguments = []): array
{
    $relay = new class($answer) implements RelayTransport
    {
        public string $sent = '';

        /** @param array<string, mixed> $answer */
        public function __construct(private readonly array $answer) {}

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            if ($frame['method'] === 'tools/call') {
                $this->sent = RelayEndpoint::encode($frame['params']);

                return ['jsonrpc' => '2.0', 'id' => $frame['id']] + $this->answer;
            }

            return ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => $frame['method'] === 'initialize'
                ? ['protocolVersion' => '2025-06-18']
                : ['tools' => [['name' => 'sheet_read', 'inputSchema' => ['type' => 'object']]]]];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };
    $manager = new HumanPlusManager($relay, new InMemoryAttachmentStore, TrustPolicy::allowing(['sheet_read']), new ResultGuard);
    $id = $manager->attach('session:one', new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 'sheet:one', 'Demo'), new Participant('agent:one', 'One', '#000000'))->id;
    try {
        $got = $manager->call('session:one', $id, 'sheet_read', $arguments);
    } catch (Throwable) {
        $got = null;
    }

    return ['got' => $got, 'sent' => $relay->sent];
}

const SHARED_STATE = ['content' => [['type' => 'text', 'text' => 'shared state']]];

it('reads a result beside an error that is null, and an error in every other case', function (array $answer, bool $read): void {
    $got = calledWith($answer)['got'];

    expect($got !== null && str_contains($got, 'shared state'))->toBe($read);
})->with([
    'a result' => [['result' => SHARED_STATE], true],
    'a result and null as error' => [['result' => SHARED_STATE, 'error' => null], true],
    'a result and an error' => [['result' => SHARED_STATE, 'error' => ['code' => 1, 'message' => 'no']], false],
    'a result and a text as error' => [['result' => SHARED_STATE, 'error' => 'no'], false],
    'a result and false as error' => [['result' => SHARED_STATE, 'error' => false], false],
    'only null as error' => [['error' => null], false],
]);

it('sends the arguments of a call as an object', function (array $arguments, string $sent): void {
    expect(calledWith(['result' => SHARED_STATE], $arguments)['sent'])->toBe('{"name":"sheet_read","arguments":'.$sent.'}');
})->with([
    'none' => [[], '{}'],
    'one' => [['cell' => 'A1'], '{"cell":"A1"}'],
    'an empty list inside' => [['cells' => []], '{"cells":[]}'],
]);

it('takes a session id only without a line break', function (string $id, bool $taken): void {
    $made = true;
    try {
        new SurfaceInvitation('https://relay.example.com', $id, str_repeat('a', 32), 'sheet:one', 'Demo');
    } catch (InvalidArgumentException) {
        $made = false;
    }

    expect($made)->toBe($taken);
})->with([
    'a plain one' => ['demo_001', true],
    'a line feed at the end' => ["demo_001\n", false],
    'a line feed in front' => ["\ndemo_001", false],
    'a carriage return at the end' => ["demo_001\r", false],
]);
