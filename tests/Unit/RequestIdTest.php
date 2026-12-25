<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\LegacyMcpClient;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;

/*
 * Several workers can use one attachment, and they share its client id. Each call must get the answer to its own
 * request, also when an answer arrives late or two calls are open at the same time.
 */

/** A relay in memory. Every client of the same client id gets every answer, in the order set here. */
final class SharedRelay
{
    /** @var list<int> the ids of all requests, in order */
    public array $ids = [];

    /** @var list<array<string, mixed>> answers that every poll and stream gets */
    public array $answers = [];

    public bool $newestFirst = false;

    /** Runs once, when the first tool call has arrived. True: its answer comes together with the next call's. Otherwise the closure gave the answer itself. */
    public ?Closure $onFirstCall = null;

    /** @var list<array<string, mixed>> */
    private array $late = [];

    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        if ($request->getMethod() === 'POST') {
            $frame = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            if (isset($frame['id'])) {
                $this->receive($frame);
            }

            return Create::promiseFor(new Response(202));
        }
        $answers = $this->newestFirst ? array_reverse($this->answers) : $this->answers;
        $stream = str_contains($request->getUri()->getPath(), '/events');
        $body = $stream
            ? implode('', array_map(fn (array $answer): string => 'data: '.json_encode($answer)."\n\n", $answers))
            : json_encode(['frames' => $answers]);

        return Create::promiseFor(new Response(200, [], $body));
    }

    public function client(): LegacyMcpClient
    {
        return new LegacyMcpClient($this->transport('long poll'));
    }

    public function transport(string $kind): RelayTransport
    {
        $http = new Client(['handler' => HandlerStack::create($this)]);

        return $kind === 'stream'
            ? new SsePostRelayTransport($http, ['relay.example.com'], 1, allowUnverifiedEgress: true)
            : new LongPollRelayTransport($http, ['relay.example.com'], 1, allowUnverifiedEgress: true, pollWaitSeconds: 1);
    }

    /** @param array<string, mixed> $frame */
    private function receive(array $frame): void
    {
        $this->ids[] = $frame['id'];
        $answer = ['jsonrpc' => '2.0', 'id' => $frame['id'], 'result' => match ($frame['method']) {
            'initialize' => ['protocolVersion' => '2025-06-18'],
            default => ['tool' => $frame['params']['name'] ?? $frame['method']],
        }];
        if ($frame['method'] === 'tools/call') {
            array_push($this->answers, ...$this->late);
            $this->late = [];
            if ($this->onFirstCall instanceof Closure) {
                [$first, $this->onFirstCall] = [$this->onFirstCall, null];
                if ($first() === true) {
                    $this->late[] = $answer;
                }

                return;
            }
        }
        $this->answers[] = $answer;
    }
}

it('gives a call its own answer when the answer to an earlier worker\'s call arrives late', function (): void {
    $relay = new SharedRelay;
    $relay->onFirstCall = fn (): bool => true;

    // The wait before the last poll can end a few milliseconds early. Then that poll finds the time over, and says so in its own words.
    expect(fn () => $relay->client()->call(relayAttachment(), 'first', []))->toThrow(function (HumanPlusException $error): void {
        expect($error->getMessage())->toBeIn([
            'Fancy relay did not deliver the correlated response before the exchange timed out.',
            'Fancy relay timed out before the correlated response arrived.',
        ]);
    });

    // The next process, with the same attachment. The answer to "first" now arrives before its own.
    $relay->answers = [];

    expect($relay->client()->call(relayAttachment(), 'second', []))->toBe(['tool' => 'second'])
        ->and(array_column($relay->answers, 'result'))->toContain(['tool' => 'first']);
});

it('gives two open calls of two workers their own answers', function (): void {
    $relay = new SharedRelay;
    $inner = null;
    $relay->onFirstCall = function () use ($relay, &$inner): bool {
        // While "first" is open, another worker makes a whole call of its own. The answer to "first" is there already.
        $relay->answers[] = ['jsonrpc' => '2.0', 'id' => end($relay->ids), 'result' => ['tool' => 'first']];
        $inner = $relay->client()->call(relayAttachment(), 'second', []);
        $relay->newestFirst = true;

        return false;
    };

    expect($relay->client()->call(relayAttachment(), 'first', []))->toBe(['tool' => 'first'])
        ->and($inner)->toBe(['tool' => 'second']);
});

it('sends every request with a number from 1 to 2147483647 as its id', function (): void {
    $relay = new SharedRelay;
    foreach (range(1, 20) as $ignored) {
        $relay->client()->call(relayAttachment(), 'any', []);
    }

    expect($relay->ids)->toHaveCount(40);
    foreach ($relay->ids as $id) {
        expect($id)->toBeInt()->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(2_147_483_647);
    }
});

it('does not start with the same ids in two processes', function (): void {
    $code = <<<'PHP'
        require $argv[1];
        $transport = new class implements Prism\HumanPlus\Contracts\RelayTransport {
            public function exchange(Prism\HumanPlus\Data\SurfaceAttachment $attachment, array $frame): array { echo $frame['id'], ' '; return ['id' => $frame['id'], 'result' => ['protocolVersion' => '2025-06-18']]; }
            public function notify(Prism\HumanPlus\Data\SurfaceAttachment $attachment, array $frame): void {}
            public function detach(Prism\HumanPlus\Data\SurfaceAttachment $attachment): void {}
        };
        $attachment = new Prism\HumanPlus\Data\SurfaceAttachment('surface_1', 'session:one', new Prism\HumanPlus\Data\SurfaceInvitation('https://relay.example.com', 'demo_001', str_repeat('a', 32), 'sheet:one', 'Demo'), new Prism\HumanPlus\Data\Participant('agent:one', 'One', '#000000'), 'php_worker_1');
        (new Prism\HumanPlus\Transport\LegacyMcpClient($transport))->call($attachment, 'any', []);
        PHP;
    $ids = [];
    foreach ([1, 2] as $ignored) {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=0', '-r', str_replace("\n", ' ', $code), dirname(__DIR__, 2).'/vendor/autoload.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $printed = explode(' ', trim((string) stream_get_contents($pipes[1])));
        array_map(fclose(...), $pipes);
        expect(proc_close($process))->toBe(0)->and($printed)->toHaveCount(2);
        array_push($ids, ...$printed);
    }

    expect(array_unique($ids))->toHaveCount(4);
});

it('takes an answer with the largest id', function (string $kind): void {
    $frame = ['jsonrpc' => '2.0', 'id' => 2_147_483_647, 'method' => 'tools/call', 'params' => ['name' => 'any']];

    expect((new SharedRelay)->transport($kind)->exchange(relayAttachment(), $frame))
        ->toBe(['jsonrpc' => '2.0', 'id' => 2_147_483_647, 'result' => ['tool' => 'any']]);
})->with(['long poll', 'stream']);
