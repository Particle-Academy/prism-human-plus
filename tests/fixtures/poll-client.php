<?php

declare(strict_types=1);

/**
 * One exchange over LongPollRelayTransport in a process of its own, because too large an answer could end it.
 *
 * php -d memory_limit=64M poll-client.php <port> <poll path> <curl|stream|native> [seconds]
 *
 * With `native`, the exchange goes over SsePostRelayTransport and its own curl requests.
 * With seconds, the exchange has that many, and the client has `stream => true` as its own default.
 */

use GuzzleHttp\Client;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require __DIR__.'/../../vendor/autoload.php';

[, $port, $path, $handler] = $argv;
$seconds = (int) ($argv[4] ?? 0);
$headers = $kept = 0;
$stack = HandlerStack::create($handler === 'stream' ? new StreamHandler : null);
// How much of the answer to the POST is kept, in memory or in a temporary file.
$stack->push(function (callable $next) use (&$kept): Closure {
    return function (RequestInterface $request, array $options) use ($next, &$kept) {
        return $next($request, $options)->then(function (ResponseInterface $response) use ($request, &$kept): ResponseInterface {
            $kept = $request->getMethod() === 'POST' ? $response->getBody()->getSize() : $kept;

            return $response;
        });
    };
});
// The client's own hook has to be called for the POST and for every poll.
$client = new Client(['on_headers' => function () use (&$headers): void {
    $headers++;
}, 'handler' => $stack, ...($seconds > 0 ? ['stream' => true] : [])]);
$transport = $handler === 'native'
    ? new SsePostRelayTransport($client, ['127.0.0.1'], 20, allowedRelayPorts: [(int) $port], allowUnverifiedEgress: true, useNativeCurl: true)
    : new LongPollRelayTransport($client, ['127.0.0.1'], $seconds ?: 20, allowedRelayPorts: [(int) $port], allowUnverifiedEgress: true, pollPath: $path);
$attachment = new SurfaceAttachment('surface_1', 'session:one', new SurfaceInvitation("http://127.0.0.1:{$port}/{$path}", 'demo_001', str_repeat('a', 32), 'sheet:one', 'Demo', true), new Participant('agent:one', 'One', '#000000'), 'php_worker_1');
$got = $error = null;
$startedAt = microtime(true);
try {
    $got = $transport->exchange($attachment, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list'])['result'];
} catch (Throwable $e) {
    $error = $e::class.': '.$e->getMessage();
}
echo json_encode(['got' => $got, 'error' => $error, 'headers' => $headers, 'kept' => $kept, 'seconds' => microtime(true) - $startedAt, 'peak' => memory_get_peak_usage()]);
