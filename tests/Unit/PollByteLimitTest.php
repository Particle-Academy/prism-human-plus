<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Exceptions\AttachmentUnauthorized;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\LongPollRelayTransport;

/*
 * The byte limit of a poll holds while the answer is read and unpacked. A small packed answer can unpack to one
 * that ends the process, so a check of the finished text would come too late.
 * The time limit holds too when the client streams by default.
 */

/**
 * What a client process of its own, with 64 MB of memory, says about one poll. Null when it said nothing.
 * With $seconds the exchange has that many, and the client has `stream => true` as its own default.
 *
 * @return array{got: mixed, error: string|null, headers: int, kept: int, seconds: float, peak: int}|null
 */
function polledFrom(string $path, string $handler, int $seconds = 0): ?array
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'poll-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $files = fn (string $name): array => [0 => ['pipe', 'r'], 1 => ['file', "{$directory}/{$name}.out", 'w'], 2 => ['file', "{$directory}/{$name}.err", 'w']];
    $server = proc_open([PHP_BINARY, __DIR__.'/../fixtures/poll-server.php', $directory.'/port'], $files('server'), $pipes);
    try {
        $until = microtime(true) + 30;
        while (! is_file($directory.'/port') || (string) file_get_contents($directory.'/port') === '') {
            if (microtime(true) > $until) {
                throw new RuntimeException('The relay did not start.');
            }
            usleep(20000);
        }
        $client = proc_open([PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', __DIR__.'/../fixtures/poll-client.php', (string) file_get_contents($directory.'/port'), $path, $handler, (string) $seconds], $files('client'), $pipes);
        proc_close($client);
        $said = json_decode((string) file_get_contents($directory.'/client.out'), true);

        return is_array($said) ? $said : null;
    } finally {
        proc_terminate($server);
        proc_close($server);
        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }
}

it('ends a poll whose small packed answer unpacks to 200 MB, and not the process', function (string $handler): void {
    $said = polledFrom('huge', $handler);

    expect($said)->not->toBeNull()
        ->and($said['got'])->toBeNull()
        ->and($said['error'])->toBe(HumanPlusException::class.': Fancy relay response exceeded the frame byte budget.')
        ->and($said['peak'])->toBeLessThan(24 * 1048576);
})->with(['curl', 'stream']);

it('holds the limit for the answer to the message too', function (string $path, string $handler): void {
    $said = polledFrom($path, $handler);

    expect($said)->not->toBeNull()
        ->and($said['got'])->toBeNull()
        ->and($said['error'])->toBe(HumanPlusException::class.': Fancy relay response exceeded the frame byte budget.')
        ->and($said['kept'])->toBeLessThan(262145)
        ->and($said['peak'])->toBeLessThan(24 * 1048576);
})->with([
    'packed, curl' => ['post-huge', 'curl'],
    'packed, stream' => ['post-huge', 'stream'],
    'not packed, native curl' => ['post-plain', 'native'],
]);

it('takes a small answer to the message with native curl', function (): void {
    expect(polledFrom('small', 'native'))->toMatchArray(['got' => ['ok' => true], 'error' => null]);
});

it('takes a packed answer inside the limit', function (string $handler): void {
    expect(polledFrom('small', $handler))->toMatchArray(['got' => ['ok' => true], 'error' => null, 'headers' => 2]);
})->with(['curl', 'stream']);

it('does not mix the answer of a redirect into the next one', function (string $handler): void {
    expect(polledFrom('moved', $handler))->toMatchArray(['got' => ['ok' => true], 'error' => null]);
})->with(['curl', 'stream']);

it('still says that the attachment is unauthorized when that answer is too large', function (string $handler): void {
    expect(polledFrom('refused', $handler)['error'] ?? null)->toStartWith(AttachmentUnauthorized::class);
})->with(['curl', 'stream']);

it('ends a request in time for a client that streams by default', function (string $path): void {
    $said = polledFrom($path, 'curl', 2);

    expect($said)->not->toBeNull()
        ->and($said['got'])->toBeNull()
        ->and($said['error'])->toStartWith(HumanPlusException::class.': ')
        // The relay holds the request for eight seconds.
        ->and($said['seconds'])->toBeLessThan(5);
})->with([
    'the poll, a byte every half second' => 'slow',
    'the poll, silence after the headers' => 'silent',
    // The answer to the message is read to its end, so a slow one is cut off too.
    'the message, its answer read to the end, a byte every half second' => 'post-slow',
    'the message, silence after the headers' => 'post-silent',
]);

it('takes an answer of exactly the limit and refuses one byte more', function (int $over, bool $taken): void {
    $body = '{"id":7,"result":{"ok":true}}';
    $transport = new LongPollRelayTransport(
        new Client(['handler' => HandlerStack::create(new MockHandler([new Response(202), new Response(200, [], $body.str_repeat(' ', $over))]))]),
        ['relay.example.com'], maxFrameBytes: strlen($body), allowUnverifiedEgress: true,
    );
    $got = $error = null;
    try {
        $got = $transport->exchange(relayAttachment(), ['jsonrpc' => '2.0', 'id' => 7])['result'];
    } catch (HumanPlusException $e) {
        $error = $e->getMessage();
    }

    expect($got)->toBe($taken ? ['ok' => true] : null)
        ->and($error)->toBe($taken ? null : 'Fancy relay response exceeded the frame byte budget.');
})->with(['the limit' => [0, true], 'one more' => [1, false]]);
