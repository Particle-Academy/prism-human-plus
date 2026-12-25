<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\SsePostRelayTransport;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** One exchange, with `egressProxy` unless its port is `none`, in a process of its own: curl reads the environment of the process. */
[, $origin, $proxyPort, $native, $certificate] = [...$argv, null];
$client = new Client($certificate === null ? [] : ['verify' => $certificate]);
$attachment = new SurfaceAttachment('surface_x', 'session:one', new SurfaceInvitation($origin, 'demo_001', str_repeat('T', 32), 'board:fixture', 'Fixture', true), new Participant('agent:one', 'Fixture', '#fff'), 'client_1');
$transport = new SsePostRelayTransport(
    $client,
    ['127.0.0.1', 'localhost'],
    timeoutSeconds: 8,
    allowedRelayPorts: [(int) parse_url($origin, PHP_URL_PORT)],
    egressProxy: $proxyPort === 'none' ? null : 'http://127.0.0.1:'.$proxyPort,
    allowUnverifiedEgress: true,
    useNativeCurl: $native === 'native',
);

try {
    $reply = $transport->exchange($attachment, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'write']]);
    echo ($reply['result'] ?? null) === ['ok' => true] ? 'returned' : 'another reply';
} catch (Throwable $error) {
    echo basename(str_replace('\\', '/', $error::class)).': '.$error->getMessage();
}
