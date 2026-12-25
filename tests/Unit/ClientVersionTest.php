<?php

declare(strict_types=1);

use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\LegacyMcpClient;

it('introduces itself with the version of the newest changelog entry', function (): void {
    $transport = new class implements RelayTransport
    {
        /** @var array<string, mixed> */
        public array $client = [];

        public function exchange(SurfaceAttachment $attachment, array $frame): array
        {
            $this->client = $frame['params']['clientInfo'] ?? [];

            return ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => ['protocolVersion' => '2025-06-18']];
        }

        public function notify(SurfaceAttachment $attachment, array $frame): void {}

        public function detach(SurfaceAttachment $attachment): void {}
    };
    $invitation = new SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 'sheet:budget', 'Budget');

    (new LegacyMcpClient($transport))->initialize(new SurfaceAttachment('surface_x', 'session:one', $invitation, new Participant('agent:prism', 'Prism', '#7c3aed'), 'client_x'));

    expect(preg_match('/^## (\d+\.\d+\.\d+)$/m', (string) file_get_contents(dirname(__DIR__, 2).'/CHANGELOG.md'), $newest))->toBe(1)
        ->and($transport->client)->toBe(['name' => 'prism-human-plus', 'version' => $newest[1]]);
});
