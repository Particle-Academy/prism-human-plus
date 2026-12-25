<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as Promises;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Transport\BoundedStream;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\StreamInterface;

/*
 * The body of a streamed response gives out what has arrived, in the pieces that are asked for.
 * No server here: the bytes arrive in the parts that a test names.
 */

/**
 * Guzzle's own buffer, which gets the next part each time it is found empty.
 * '' is a step that brought nothing, a closure is code that runs in a step, and
 * null is silence: from there on nothing comes, and the transfer does not end.
 */
final class ArrivingParts implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    /** @param list<string|Closure|null> $parts */
    public function __construct(private array $parts, private readonly PromiseInterface $transfer)
    {
        $this->stream = new BufferStream(16777216);
    }

    public function getSize(): ?int
    {
        $size = $this->stream->getSize();
        if ($size !== 0 || $this->parts === [null]) {
            return $size;
        }
        $part = array_shift($this->parts);
        if ($part instanceof Closure) {
            $part();
        } elseif ($part !== null) {
            $this->stream->write($part);
        } elseif ($this->transfer->getState() === PromiseInterface::PENDING) {
            $this->transfer->resolve(null);
        }

        return $size;
    }

    /** As the buffer does it: the whole text at once, not a copy made of pieces. */
    public function getContents(): string
    {
        return $this->stream->getContents();
    }

    /** How much is waiting, without anything arriving. */
    public function waiting(): int
    {
        return (int) $this->stream->getSize();
    }
}

/**
 * The package's body with these parts on their way.
 *
 * @param  list<string|Closure|null>  $parts
 */
function bodyOf(array $parts, float $seconds = 10, ?PromiseInterface $transfer = null, ?CurlMultiHandler $curl = null): BoundedStream
{
    $transfer ??= new Promise;
    $class = new ReflectionClass(BoundedStream::class);
    $body = $class->newInstanceWithoutConstructor();
    foreach (['deadline' => microtime(true) + $seconds, 'transfer' => $transfer, 'curl' => $curl, 'stream' => new ArrivingParts($parts, $transfer)] as $name => $value) {
        $class->getProperty($name)->setValue($body, $value);
    }

    return $body;
}

/**
 * What Guzzle's own buffer gives for the same parts and the same reads.
 *
 * @param  list<string>  $parts
 * @param  list<int>  $lengths
 * @return list<string>
 */
function readsOfTheBuffer(array $parts, array $lengths): array
{
    $buffer = new BufferStream(16777216);
    $reads = [];
    foreach ($lengths as $length) {
        while ($buffer->getSize() === 0 && $parts !== []) {
            $buffer->write(array_shift($parts));
        }
        $reads[] = $buffer->read($length);
    }

    return $reads;
}

it('gives almost 16 MiB in small reads without copying the rest each time', function (): void {
    $size = 16777216 - 1;
    $sent = substr(str_repeat(implode('', array_map(chr(...), range(0, 255))).'fancy', 64282), 0, $size);
    $body = bodyOf([$sent]);
    $hash = hash_init('sha256');
    $given = $reads = $most = 0;
    // A read may need memory for its own bytes, not for the rest. At the first one the rest is almost 16 MiB.
    while (! $body->eof()) {
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $bytes = $body->read(8192);
        $most = max($most, memory_get_peak_usage() - $before);
        $reads++;
        $given += strlen($bytes);
        hash_update($hash, $bytes);
    }

    expect(strlen($sent))->toBe($size)
        ->and($given)->toBe($size)
        // 2048 full or almost full ones, and the one that finds the end.
        ->and($reads)->toBe(2049)
        ->and(hash_final($hash))->toBe(hash('sha256', $sent))
        ->and($most)->toBeLessThan(1048576);
});

it('gives the same pieces as the buffer of Guzzle', function (array $parts, array $lengths): void {
    $body = bodyOf($parts);
    $reads = array_map($body->read(...), $lengths);

    expect($reads)->toBe(readsOfTheBuffer($parts, $lengths))
        ->and(implode('', $reads))->toBe(implode('', $parts))
        ->and($body->eof())->toBeTrue();
})->with([
    'reads that end inside a part' => [['abcdefgh', 'ijk'], [3, 3, 3, 3, 3]],
    'reads that end where a part ends' => [['abcd', 'efgh'], [2, 2, 4, 1]],
    'reads larger than what is there' => [['abc', 'defgh', 'i'], [100, 100, 100, 100]],
    'steps that bring nothing' => [['', 'ab', '', '', 'cd', ''], [1, 1, 1, 1, 1]],
    'reads of one byte' => [['abc', 'd'], [1, 1, 1, 1, 1]],
    'reads of no bytes' => [['abc'], [0, 2, 0, 1, 0]],
    'no bytes at all' => [[], [5]],
]);

it('is at its end only when nothing is left to read', function (): void {
    $body = bodyOf(['abc']);
    $seen = [$body->eof()];
    foreach ([2, 1, 1] as $length) {
        $seen[] = $body->read($length);
        $seen[] = $body->eof();
    }

    // After "c" the other side could still send something. Only the read after it finds the end.
    expect($seen)->toBe([false, 'ab', false, 'c', false, '', true]);
});

it('gives what has arrived after the time is over, and nothing more', function (): void {
    $cancelled = 0;
    $transfer = new Promise(null, static function () use (&$cancelled): void {
        $cancelled++;
    });
    $body = bodyOf(['abcdef', null], 0.2, $transfer);
    $seen = [$body->read(2)];
    usleep(300_000);
    array_push($seen, $body->eof(), $body->read(2), $body->read(8192), $cancelled);
    // Nothing is left now, so this read looks at the clock and ends the connection.
    array_push($seen, $body->read(8192), $cancelled, $body->eof());

    expect($seen)->toBe(['ab', false, 'cd', 'ef', 0, '', 1, true]);
});

it('leaves what has arrived readable when it is closed', function (): void {
    $cancelled = 0;
    $transfer = new Promise(null, static function () use (&$cancelled): void {
        $cancelled++;
    });
    $body = bodyOf(['abcdef'], 10, $transfer);
    $seen = [$body->read(2)];
    $body->close();

    expect([...$seen, $cancelled, $body->eof(), $body->read(3), $body->eof(), $body->read(3), $body->eof(), $body->read(3)])
        ->toBe(['ab', 1, false, 'cde', false, 'f', true, '']);
});

it('gives nothing after it is detached', function (): void {
    $body = bodyOf(['abcdef']);

    expect([$body->read(2), $body->eof(), $body->detach(), $body->read(8192), $body->eof(), $body->read(8192)])->toBe(['ab', false, null, '', true, '']);
});

it('gives all that is left as one text', function (Closure $all): void {
    $body = bodyOf(['abcd', '', 'efgh']);
    $first = $body->read(3);

    expect([$first, $all($body), $body->eof()])->toBe(['abc', 'defgh', true]);
})->with([
    'getContents' => [fn (StreamInterface $body): string => $body->getContents()],
    'as a string' => [fn (StreamInterface $body): string => (string) $body],
]);

it('keeps every byte when other code reads the same body in a step', function (): void {
    $seen = ['nested read' => null, 'within' => null, 'left in the buffer of Guzzle' => null];
    $body = null;
    // Guzzle's curl handler runs the queue of promises in each of its steps. So this is where a callback of the application comes in.
    $task = static function () use (&$body, &$seen): void {
        $within = array_column(array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $call): bool => in_array($call['class'] ?? '', [BoundedStream::class, CurlMultiHandler::class], true)), 'function');
        $seen['nested read'] = $body->read(2);
        $seen['within'] = array_values(array_intersect($within, ['tick', 'step', 'read']));
        $seen['left in the buffer of Guzzle'] = (new ReflectionClass(BoundedStream::class))->getProperty('stream')->getValue($body)->waiting();
    };
    $body = bodyOf(['ab', static fn () => Promises::queue()->add($task), 'cdefgh', 'ij'], curl: new CurlMultiHandler(['select_timeout' => 0.01]));
    $seen['reads'] = array_map($body->read(...), [2, 3, 3, 3, 3]);
    $seen['at its end'] = $body->eof();

    // The nested read took "cd" of "cdefgh". Nothing of the rest is in Guzzle's buffer, so the body held it when the read around it went on.
    expect($seen)->toBe(['nested read' => 'cd', 'within' => ['tick', 'step', 'read'], 'left in the buffer of Guzzle' => 0, 'reads' => ['ab', 'efg', 'h', 'ij', ''], 'at its end' => true]);
});

it('keeps the order when other code writes into the body', function (): void {
    $body = bodyOf(['abcdef', 'ghi']);
    $all = $body->read(2);
    $body->write('XY');
    while (! $body->eof()) {
        $all .= $body->read(8192);
    }

    expect($all)->toBe('abcdefXYghi');
});

it('refuses a negative length and loses nothing by it', function (): void {
    $body = bodyOf(['abcdef']);
    $first = $body->read(2);

    expect(fn (): string => $body->read(-1))->toThrow(RuntimeException::class, 'negative')
        ->and([$first, $body->read(8192)])->toBe(['ab', 'cdef']);
});

it('finds the answer wherever its event is cut in two', function (): void {
    $event = "data: {\"jsonrpc\":\"2.0\",\"id\":7,\"result\":{\"ok\":true}}\n\n";
    $replies = [];
    for ($cut = 1; $cut < strlen($event); $cut++) {
        $body = bodyOf([': before'."\n\n".substr($event, 0, $cut), '', substr($event, $cut).": after\n\n"]);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(202), new Response(200, ['Content-Type' => 'text/event-stream'], $body)]))]);
        $transport = new SsePostRelayTransport($client, ['127.0.0.1'], 8, allowedRelayPorts: [9], allowUnverifiedEgress: true);
        $attachment = new SurfaceAttachment('surface_x', 'session:one', new SurfaceInvitation('http://127.0.0.1:9', 'demo_001', str_repeat('T', 32), 'board:fixture', 'Fixture', true), new Participant('agent:one', 'Fixture', '#fff'), 'client_1');
        $replies[$cut] = $transport->exchange($attachment, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'write']])['result'] ?? null;
    }

    expect($replies)->toHaveCount(strlen($event) - 1)
        ->and(array_unique($replies, SORT_REGULAR))->toBe([1 => ['ok' => true]]);
});
