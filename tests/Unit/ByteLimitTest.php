<?php

declare(strict_types=1);

use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\ToolDefinition;
use Prism\HumanPlus\Exceptions\ToolRefused;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\InMemoryAttachmentStore;
use Prism\HumanPlus\Tools\SurfaceTool;
use Prism\Prism\ValueObjects\ToolError;

/** A tool of a surface that answers every call with this text, behind the default limit of 65,536 bytes. */
function toolAnswering(string $text): SurfaceTool
{
    $relay = new class($text) implements RelayTransport
    {
        public function __construct(private string $text) {}

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            return ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => match ($frame['method']) {
                'initialize' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'serverInfo' => ['name' => 'surface', 'version' => '1']],
                'tools/list' => ['tools' => [['name' => 't', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']]]],
                default => ['content' => [['type' => 'text', 'text' => $this->text]], 'isError' => false],
            }];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };
    $manager = new HumanPlusManager($relay, new InMemoryAttachmentStore, TrustPolicy::allowing(['t']), new ResultGuard);
    $attachment = $manager->attach('session:one', new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 's', 'Demo'), new Participant('agent:one', 'One', '#000000'));

    return new SurfaceTool($manager, 'session:one', $attachment->id, ToolDefinition::from(['name' => 't', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']]), false);
}

it('counts the text before it is escaped, so the model can read more than the limit', function (): void {
    expect(strlen(toolAnswering(str_repeat('<', 65536))()))->toBe(262611);
});

it('counts three bytes for each replacement character of text that is not valid UTF-8', function (): void {
    $answered = toolAnswering(str_repeat("\xFF", 21845))();

    expect($answered)->toContain("\n".str_repeat("\u{FFFD}", 21845)."\n")
        ->and(strlen(str_repeat("\u{FFFD}", 21845)))->toBe(65535);
});

it('refuses text that is over the limit only through its replacement characters', function (): void {
    $tool = toolAnswering(str_repeat("\xFF", 21846));

    // What the application gets, then what the model gets.
    expect(fn () => $tool())->toThrow(ToolRefused::class, 'Human+ tool result exceeds the declared byte budget.');
    $forTheModel = $tool->handle();
    expect($forTheModel)->toBeInstanceOf(ToolError::class)
        ->and($forTheModel->message)->toContain('exceeds the declared byte budget')->not->toContain("\u{FFFD}");
});
