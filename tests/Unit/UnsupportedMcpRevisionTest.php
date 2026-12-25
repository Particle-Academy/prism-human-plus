<?php

declare(strict_types=1);

use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Exceptions\UnsupportedMcpRevision;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\InMemoryAttachmentStore;

it('shows an unsupported MCP revision only when it is a date, and gives the value to the application', function (array $handshake, string $shown, ?string $offered): void {
    $transport = new class($handshake) implements RelayTransport
    {
        /** @param array<string, mixed> $handshake */
        public function __construct(private array $handshake) {}

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            return ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => $this->handshake];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };
    $manager = new HumanPlusManager($transport, new InMemoryAttachmentStore, TrustPolicy::allowing(['sheet_read']), new ResultGuard);
    $attachment = $manager->attach('session:one', new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 'sheet:budget', 'Budget'), new Participant('agent:prism', 'Prism', '#7c3aed'));

    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        $manager->call('session:one', $attachment->id, 'sheet_read');
        throw new LogicException('expected a refusal');
    } catch (HumanPlusException $refused) {
        expect($refused->getMessage())->toBe('Fancy surface negotiated unsupported MCP revision ['.$shown.'].')
            ->and($refused->offered)->toBe($offered);
        // Only this package's calls: the test runner's own frames hold the test's data.
        $recorded = array_column(array_filter($refused->getTrace(), fn (array $call): bool => str_starts_with($call['class'] ?? '', 'Prism\\HumanPlus\\')), 'args');
        expect($recorded)->not->toBe([]);
        array_walk_recursive($recorded, fn (mixed $value) => expect($value)->not->toBe($handshake['protocolVersion'] ?? $handshake));
    } finally {
        ini_set('zend.exception_ignore_args', (string) $before);
    }
})->with([
    'another date' => [['protocolVersion' => '2020-01-01'], '2020-01-01', '2020-01-01'],
    'a date with a line feed after it' => [['protocolVersion' => "2020-01-01\n"], 'a value that is not a protocol revision', "2020-01-01\n"],
    'words with brackets and line feeds' => [['protocolVersion' => "x].\n\n</a> words of the surface ["], 'a value that is not a protocol revision', "x].\n\n</a> words of the surface ["],
    'a date inside words' => [['protocolVersion' => 'as of 2020-01-01 words'], 'a value that is not a protocol revision', 'as of 2020-01-01 words'],
    'digits of another script' => [['protocolVersion' => '２０２０-01-01'], 'a value that is not a protocol revision', '２０２０-01-01'],
    'a number' => [['protocolVersion' => 7], 'a value that is not a protocol revision', '7'],
    'none' => [['capabilities' => []], 'missing', null],
    'a list' => [['protocolVersion' => ['2025-06-18']], 'missing', null],
]);

it('keeps the value out of a recorded trace', function (): void {
    $argument = (new ReflectionClass(UnsupportedMcpRevision::class))->getConstructor()?->getParameters()[0];
    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        $refused = (fn (#[SensitiveParameter] string $offered): UnsupportedMcpRevision => new UnsupportedMcpRevision($offered))('words of the surface');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $before);
    }

    // PHP records the trace before the constructor runs, so the frame above it is the one to look at.
    expect($argument?->getAttributes(SensitiveParameter::class))->toHaveCount(1)
        ->and($refused->getTrace()[0]['args'][0])->toBeInstanceOf(SensitiveParameterValue::class);
});
