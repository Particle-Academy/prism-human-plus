<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\BoundedStream;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * On Guzzle 7 the package sets one curl option that Guzzle announces a deprecation for.
 * Your application's error handler does not get that one, and gets every other one.
 */

/**
 * One exchange with a relay on 127.0.0.1, with $handler as the error handler of the application.
 * $text is a deprecation that comes up while Guzzle starts the stream: the body of the request raises it when Guzzle reads its size.
 *
 * @return array{outcome: string, raised: int, bounded: list<bool>}
 */
function exchangeWithNotice(Closure $handler, ?string $text): array
{
    $directory = sys_get_temp_dir().'/notice-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $log = $directory.'/requests.log';
    $server = proc_open([PHP_BINARY, __DIR__.'/../fixtures/egress-server.php', $log], [0 => ['pipe', 'r'], 1 => ['file', $directory.'/server.out', 'w'], 2 => ['file', $directory.'/server.err', 'w']], $pipes);
    $seen = ['outcome' => '', 'raised' => 0, 'bounded' => []];
    try {
        $until = microtime(true) + 10;
        while (! str_ends_with($ports = is_file($log) ? (string) file_get_contents($log) : '', "\n")) {
            if (microtime(true) >= $until) {
                throw new RuntimeException('The fixture server did not start: '.file_get_contents($directory.'/server.err'));
            }
            usleep(20_000);
        }
        $port = (int) $ports;
        $stack = HandlerStack::create();
        $stack->push(Middleware::mapResponse(static function (ResponseInterface $response) use (&$seen): ResponseInterface {
            $seen['bounded'][] = $response->getBody() instanceof BoundedStream;

            return $response;
        }));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use ($text, &$seen): RequestInterface {
            return $text === null || $request->getMethod() !== 'GET' ? $request : $request->withBody(FnStream::decorate(Utils::streamFor(''), [
                'getSize' => static function () use ($text, &$seen): int {
                    $starting = array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $call): bool => ($call['class'] ?? '') === BoundedStream::class && $call['function'] === 'start');
                    if ($seen['raised'] === 0 && $starting !== []) {
                        $seen['raised']++;
                        @trigger_error($text, E_USER_DEPRECATED);
                    }

                    return 0;
                },
            ]));
        }));
        $transport = new SsePostRelayTransport(new Client(['handler' => $stack]), ['127.0.0.1'], 8, allowedRelayPorts: [$port], allowUnverifiedEgress: true);
        $attachment = new SurfaceAttachment('surface_x', 'session:one', new SurfaceInvitation('http://127.0.0.1:'.$port, 'demo_001', str_repeat('T', 32), 'board:fixture', 'Fixture', true), new Participant('agent:one', 'Fixture', '#fff'), 'client_1');
        set_error_handler($handler);
        try {
            $reply = $transport->exchange($attachment, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'write']]);
            $seen['outcome'] = ($reply['result'] ?? null) === ['ok' => true] ? 'returned' : 'another reply';
        } catch (Throwable $error) {
            $seen['outcome'] = $error::class.': '.$error->getMessage();
        } finally {
            restore_error_handler();
        }

        return $seen;
    } finally {
        proc_terminate($server);
        proc_close($server);
        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }
}

it('keeps the deprecation of its own option from an error handler that throws', function (?string $text): void {
    $seen = exchangeWithNotice(static function (int $type, string $message, string $file, int $line): bool {
        // Not E_DEPRECATED: PHP itself gives that one while it loads older packages.
        return $type === E_USER_DEPRECATED ? throw new ErrorException($message, 0, $type, $file, $line) : true;
    }, $text);

    expect($seen)->toBe(['outcome' => 'returned', 'raised' => $text === null ? 0 : 1, 'bounded' => [false, true]]);
})->with([
    'as Guzzle says it' => [null],
    'in other words' => ['Since guzzlehttp/guzzle 7.99: The cURL option CURLOPT_SUPPRESS_CONNECT_HEADERS will not be accepted any more.'],
])->skip(ClientInterface::MAJOR_VERSION >= 8, 'Guzzle 8 needs no such option.');

it('leaves every other deprecation to the error handler of the application', function (): void {
    $text = 'Since vendor/other 1.2: Something else is deprecated.';
    $told = [];
    $seen = exchangeWithNotice(static function (int $type, string $message) use (&$told): bool {
        if ($type === E_USER_DEPRECATED) {
            $told[] = $message;
        }

        return true;
    }, $text);

    expect($seen)->toBe(['outcome' => 'returned', 'raised' => 1, 'bounded' => [false, true]])
        ->and($told)->toBe([$text]);
});
