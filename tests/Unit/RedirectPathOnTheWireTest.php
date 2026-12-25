<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\SsePostRelayTransport;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * The path a real server receives after a redirect. RedirectAddressTest looks at the
 * address given to the HTTP client's handler; this one looks at what was sent.
 */
it('sends the path a redirect names, whichever way its accents are written', function (string $location, string $received): void {
    $relay = RedirectLoopback::start('127.0.0.1');

    try {
        $relay->answer([['match' => '/inbox', 'status' => 307, 'location' => $location]]);
        $attachment = new SurfaceAttachment(
            'surface_1', 'session:one',
            new SurfaceInvitation($relay->origin().'/relay', 'demo_001', 'fake-relay-token-00000000000000000001', 'sheet:one', 'Demo', allowInsecureLoopback: true),
            new Participant('agent:one', 'One', '#000000'), 'php_worker_1',
        );

        (new SsePostRelayTransport(new Client, ['127.0.0.1'], 5, allowedRelayPorts: [$relay->port], allowUnverifiedEgress: true))
            ->notify($attachment, ['jsonrpc' => '2.0', 'method' => 'ping']);

        $requests = $relay->requests();
        expect($requests)->toHaveCount(2)
            ->and($requests[0]['uri'])->toContain('/inbox')
            ->and($requests[1]['uri'])->toBe($received)
            ->and($requests[1]['method'])->toBe('POST');
    } finally {
        $relay->stop();
    }
})->with([
    'as UTF-8' => ["/\u{E9}t\u{E9}", '/%C3%A9t%C3%A9'],
    'percent-encoded' => ['/%C3%A9t%C3%A9', '/%C3%A9t%C3%A9'],
    'both' => ["/\u{E9}t%C3%A9?q=\u{E9}", '/%C3%A9t%C3%A9?q=%C3%A9'],
]);
