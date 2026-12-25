<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\BoundedStream;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\SsePostRelayTransport;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** One exchange with `new Client`, in a process of its own: `allow_url_fopen` cannot be changed while PHP runs. */
[, $origin, $way, $limit] = $argv;
$attachment = new SurfaceAttachment('surface_x', 'session:one', new SurfaceInvitation($origin, 'demo_001', str_repeat('T', 32), 'board:fixture', 'Fixture', true), new Participant('agent:one', 'Fixture', '#fff'), 'client_1');
$settings = ['http' => new Client, 'allowedRelayHosts' => ['127.0.0.1'], 'timeoutSeconds' => (int) $limit, 'allowedRelayPorts' => [(int) parse_url($origin, PHP_URL_PORT)], 'allowUnverifiedEgress' => true];
$transport = $way === 'long polling'
    ? new LongPollRelayTransport(...$settings, pollWaitSeconds: 1)
    : new SsePostRelayTransport(...$settings, useNativeCurl: $way === 'native');

try {
    $reply = $transport->exchange($attachment, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'write']]);
    $outcome = ($reply['result'] ?? null) === ['ok' => true] ? 'returned' : 'another reply';
} catch (Throwable $error) {
    $outcome = basename(str_replace('\\', '/', $error::class)).': '.$error->getMessage();
}
echo json_encode(['setting' => (bool) ini_get('allow_url_fopen'), 'default handler' => BoundedStream::clientFor(new Client, microtime(true) + 1) !== null, 'outcome' => $outcome], JSON_THROW_ON_ERROR);
