<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Orchestra\Testbench\TestCase;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\ToolDefinition;
use Prism\HumanPlus\Exceptions\ArgumentsRefused;
use Prism\HumanPlus\Exceptions\AttachmentEnded;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Exceptions\ResultTooLarge;
use Prism\HumanPlus\Exceptions\SurfaceChangedUnderYou;
use Prism\HumanPlus\Exceptions\SurfaceToolFailed;
use Prism\HumanPlus\Exceptions\ToolNotOffered;
use Prism\HumanPlus\Exceptions\ToolRefused;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\InMemoryAttachmentStore;
use Prism\HumanPlus\Tools\SurfaceTool;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Prism\Prism\ValueObjects\ToolError;

uses(TestCase::class);

const FIXED_TEXT = 'Tool execution error: the tool failed and gave no result. It may already have done part of its work. Trying again with the same input may not help.';

/**
 * A surface with the tool `cell_write`.
 *
 * @param  array<string, array<string, mixed>>  $answers  what it answers to a method, in place of its usual result
 */
function answeringSurface(array $answers): RelayTransport
{
    return new class($answers) implements RelayTransport
    {
        public int $calls = 0;

        /** @param array<string, array<string, mixed>> $answers */
        public function __construct(private array $answers) {}

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            $method = $frame['method'];
            $this->calls += $method === 'tools/call' ? 1 : 0;

            return ['jsonrpc' => '2.0', 'id' => $frame['id']] + ($this->answers[$method] ?? ['result' => match ($method) {
                'initialize' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'serverInfo' => ['name' => 'surface', 'version' => '1']],
                'tools/list' => ['tools' => [['name' => 'cell_write', 'description' => 'Writes a cell.', 'inputSchema' => ['type' => 'object']]]],
                default => ['content' => [['type' => 'text', 'text' => 'written']]],
            }]);
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };
}

/** @return array{SurfaceTool, HumanPlusManager, string} the tool, its manager and the id of the attachment */
function toolOfSurface(RelayTransport $relay, string $name = 'cell_write', ?TrustPolicy $trust = null): array
{
    $manager = new HumanPlusManager($relay, new InMemoryAttachmentStore, $trust ?? TrustPolicy::allowing(['cell_write']), new ResultGuard(200));
    $id = $manager->attach('session:one', new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 'sheet:one', 'Demo'), new Participant('agent:one', 'One', '#000000'))->id;

    return [new SurfaceTool($manager, 'session:one', $id, ToolDefinition::from(['name' => $name, 'description' => 'Writes a cell.', 'inputSchema' => ['type' => 'object']]), false), $manager, $id];
}

function whatTheModelReads(SurfaceTool $tool): string
{
    $answer = $tool->handle();

    expect($answer)->toBeInstanceOf(ToolError::class);

    return $answer->message;
}

beforeEach(function (): void {
    Exceptions::fake();
});

it('answers the model with the text of a refusal it can act on', function (string $method, array $answer, string $class, array $words, int $calls): void {
    [$tool] = toolOfSurface($relay = answeringSurface([$method => $answer]));

    expect(whatTheModelReads($tool))->toContain(...$words)
        ->and($relay->calls)->toBe($calls)
        ->and(fn () => $tool())->toThrow($class);
    Exceptions::assertNothingReported();
})->with([
    'a tool the surface no longer offers' => ['tools/list', ['result' => ['tools' => []]], ToolNotOffered::class, ['[cell_write] is not trusted or was not offered'], 0],
    'a result over the limit' => ['tools/call', ['result' => ['content' => [['type' => 'text', 'text' => str_repeat('x', 201)]]]], ResultTooLarge::class, ['exceeds the declared byte budget', 'The call has already run'], 1],
    'an error result over the limit' => ['tools/call', ['result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => str_repeat('x', 201)]]]], ResultTooLarge::class, ['The call has already run'], 1],
    'an error result' => ['tools/call', ['result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => 'The cell is <locked>.']]]], SurfaceToolFailed::class, ['<untrusted-tool-output source="human-plus:sheet:one" tool="cell_write"', 'The cell is &lt;locked&gt;.'], 1],
    'refused arguments' => ['tools/call', ['error' => ['code' => -32602, 'message' => 'The cell <is> missing.']], ArgumentsRefused::class, ['<untrusted-tool-output source="human-plus:sheet:one" tool="cell_write"', '[-32602]: The cell &lt;is&gt; missing.'], 1],
    'a surface that changed' => ['tools/call', ['error' => ['code' => 409]], SurfaceChangedUnderYou::class, ['`cell_write` was NOT applied', 'Read the surface again'], 1],
]);

it('tells the model that its attachment has ended', function (): void {
    [$tool, $manager, $id] = toolOfSurface($relay = answeringSurface([]));
    $manager->detach('session:one', $id);

    expect(whatTheModelReads($tool))->toContain('Human+ attachment is [detached]')
        ->and($relay->calls)->toBe(0)
        ->and(fn () => $tool())->toThrow(AttachmentEnded::class);
    Exceptions::assertNothingReported();
});

it('tells the model that the surface is gone', function (): void {
    $gone = new Client(['handler' => HandlerStack::create(new MockHandler(array_fill(0, 4, new Response(410))))]);
    [$tool, $manager, $id] = toolOfSurface(new SsePostRelayTransport($gone, ['relay.example.com'], allowUnverifiedEgress: true));

    expect(whatTheModelReads($tool))->toContain('The Fancy surface is gone; this attachment cannot resume.')
        ->and($manager->status('session:one', $id)->state->value)->toBe('surface_unavailable');
    Exceptions::assertNothingReported();
});

it('answers the model with a fixed text and reports every other failure', function (string $method, array $answer, string $class, string $reported, int $calls): void {
    [$tool] = toolOfSurface($relay = answeringSurface([$method => $answer]));

    expect(whatTheModelReads($tool))->toBe(FIXED_TEXT)
        ->and($relay->calls)->toBe($calls);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (HumanPlusException $e): bool => $e::class === $class && str_contains($e->getMessage(), $reported));
})->with([
    'an internal error of the surface' => ['tools/call', ['error' => ['code' => -32603, 'message' => 'The words of the surface.']], HumanPlusException::class, 'The words of the surface.', 1],
    'an error with a code of the surface' => ['tools/call', ['error' => ['code' => -32000, 'message' => 'The words of the surface.']], HumanPlusException::class, 'The words of the surface.', 1],
    'the code as text' => ['tools/call', ['error' => ['code' => '-32602', 'message' => 'The words of the surface.']], HumanPlusException::class, 'The words of the surface.', 1],
    'an error without a code' => ['tools/call', ['error' => ['message' => 'The words of the surface.']], HumanPlusException::class, 'The words of the surface.', 1],
    'an error text over the limit' => ['tools/call', ['error' => ['code' => -32602, 'message' => str_repeat('x', 201)]], ToolRefused::class, 'error text of the Fancy surface exceeds', 1],
    'refused parameters of the list' => ['tools/list', ['error' => ['code' => -32602, 'message' => 'The words of the surface.']], HumanPlusException::class, 'The words of the surface.', 0],
    'refused parameters of the handshake' => ['initialize', ['error' => ['code' => -32602, 'message' => 'The words of the surface.']], HumanPlusException::class, 'The words of the surface.', 0],
    'an answer without a result' => ['tools/call', [], HumanPlusException::class, 'malformed JSON-RPC result', 1],
]);

it('reports a trust setting that is missing', function (): void {
    [$tool] = toolOfSurface($relay = answeringSurface([]), trust: TrustPolicy::undeclared());

    expect(whatTheModelReads($tool))->toBe(FIXED_TEXT)
        ->and($relay->calls)->toBe(0);
    Exceptions::assertReported(fn (ToolRefused $e): bool => str_contains($e->getMessage(), 'trust is undeclared'));
});

it('keeps the classes an application may already catch', function (string $class, string $parent): void {
    expect(is_subclass_of($class, $parent))->toBeTrue();
})->with([
    [ToolNotOffered::class, ToolRefused::class],
    [ResultTooLarge::class, ToolRefused::class],
    [AttachmentEnded::class, HumanPlusException::class],
    [SurfaceToolFailed::class, HumanPlusException::class],
    [ArgumentsRefused::class, HumanPlusException::class],
]);
