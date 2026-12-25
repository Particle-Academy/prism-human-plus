<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Prism\HumanPlus\Contracts\AttachmentStore;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\SurfaceRevision;
use Prism\HumanPlus\Enums\AttachmentState;
use Prism\HumanPlus\Exceptions\AttachmentUnauthorized;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Exceptions\SurfaceChangedUnderYou;
use Prism\HumanPlus\Exceptions\SurfaceUnavailable;
use Prism\HumanPlus\HumanPlusManager;
use Prism\HumanPlus\Security\ResultGuard;
use Prism\HumanPlus\Security\TrustPolicy;
use Prism\HumanPlus\Stores\InMemoryAttachmentStore;
use Prism\HumanPlus\Stores\LaravelAttachmentStore;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\RelayEndpoint;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Clock;

require_once __DIR__.'/../Support/Clock.php';

/*
 * `timeoutSeconds` limits a whole exchange, and a worker whose lock on the attachment has ended sends nothing more.
 * The clock is moved instead of waiting.
 */

const RELAY_TIMED_OUT = 'Fancy relay timed out before the correlated response arrived.';

beforeEach(function (): void {
    Clock::$ahead = 0.0;
    Clock::$pauseAt = null;
});
afterEach(function (): void {
    Clock::$ahead = 0.0;
    Clock::$pauseAt = null;
    Carbon::setTestNow();
});

/** A relay that answers every frame and records each request. $seconds is what one request takes, by its method and frame. */
final class TimedRelay
{
    /** @var list<array{name: string, timeout: float, read_timeout: mixed}> */
    public array $sent = [];

    /** @var array<string, mixed> */
    private array $frame = [];

    /** @param array<string, float> $seconds */
    public function __construct(private readonly array $seconds = [], private readonly ?Closure $answer = null) {}

    /** @param array<string, mixed> $options */
    public function client(array $options = []): Client
    {
        return new Client(['handler' => HandlerStack::create(function (RequestInterface $request, array $options) {
            if ($request->getMethod() === 'POST') {
                $this->frame = json_decode((string) $request->getBody(), true) ?? ['method' => 'detach'];
            }
            $name = $request->getMethod().' '.$this->frame['method'];
            $this->sent[] = ['name' => $name, 'timeout' => (float) $options['timeout'], 'read_timeout' => $options['read_timeout'] ?? null];
            Clock::$ahead += $this->seconds[$name] ?? 0;

            return Create::promiseFor(($this->answer)?->__invoke($request, $this->frame) ?? $this->reply($request));
        })] + $options);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_column($this->sent, 'name');
    }

    private function reply(RequestInterface $request): Response
    {
        if ($request->getMethod() === 'POST') {
            return new Response(202);
        }
        $json = json_encode(['jsonrpc' => '2.0', 'id' => $this->frame['id'] ?? null, 'result' => match ($this->frame['method']) {
            'initialize' => ['protocolVersion' => '2025-06-18'],
            'tools/list' => ['tools' => [['name' => 'sheet_write', 'inputSchema' => ['type' => 'object']]]],
            default => ['content' => [['type' => 'text', 'text' => 'done']]],
        }], JSON_THROW_ON_ERROR);

        return new Response(200, [], str_contains($request->getUri()->getPath(), '/events') ? "data: {$json}\n\n" : $json);
    }
}

function timedAttachment(): SurfaceAttachment
{
    return new SurfaceAttachment('surface_timed', 'session:one', new SurfaceInvitation('http://127.0.0.1:1', 'demo_001', 'a-made-up-relay-token', 'sheet:budget', 'Budget', true), new Participant('agent:prism', 'Prism', '#7c3aed'), 'php_0123456789abcdef');
}

function timedTransport(string $kind, TimedRelay $relay, int $seconds, array $client = []): RelayTransport
{
    $class = $kind === 'polling' ? LongPollRelayTransport::class : SsePostRelayTransport::class;

    return new $class($relay->client($client), ['127.0.0.1'], $seconds, allowedRelayPorts: [1], allowUnverifiedEgress: true);
}

/** @return array{0: LaravelAttachmentStore, 1: Repository} */
function lockingStore(mixed ...$more): array
{
    $cache = new Repository(new ArrayStore);
    $factory = new class($cache) implements Factory
    {
        public function __construct(private Repository $cache) {}

        public function store($name = null): Repository
        {
            return $this->cache;
        }
    };

    return [new LaravelAttachmentStore($factory, new Encrypter(str_repeat('k', 32), 'aes-256-cbc'), null, 'prism-human-plus:', 86400, ...$more), $cache];
}

function timedManager(RelayTransport $transport, AttachmentStore $store): HumanPlusManager
{
    $store->put(timedAttachment());

    return new HumanPlusManager($transport, $store, TrustPolicy::allowing(['sheet_write']), new ResultGuard);
}

/** Another worker has its own lock, so the end of this one's does not count for it. */
function anotherWorkerStores(AttachmentStore $store, SurfaceAttachment $attachment): void
{
    $ahead = Clock::$ahead;
    Clock::$ahead = 0.0;
    $store->put($attachment);
    Clock::$ahead = $ahead;
}

/**
 * One call. While it runs, another worker stores the revision "newer". When $afterLock is true a long
 * preamble (inside its own limit) consumes the lock first, so the answer lands after the lock has ended;
 * otherwise the answer lands early, inside the lock.
 *
 * @return array{0: mixed, 1: string|null} what the caller got, and the revision stored at the end
 */
function answeredAfter(bool $afterLock, string $what): array
{
    [$store] = lockingStore();
    $seconds = $afterLock
        ? ['GET initialize' => 120, 'GET tools/list' => 100, 'GET tools/call' => 50]
        : ['GET tools/call' => 10];
    $relay = new TimedRelay($seconds, function (RequestInterface $request, array $frame) use ($store, $what): ?Response {
        if ($request->getMethod() === 'POST' || ! in_array($frame['method'], ['tools/list', 'tools/call'], true)) {
            return null;
        }
        if ($frame['method'] === 'tools/call') {
            anotherWorkerStores($store, timedAttachment()->withRevision(SurfaceRevision::observed('newer', 'another worker')));
        }
        $answer = match (true) {
            $frame['method'] === 'tools/list' => ['result' => ['tools' => [['name' => 'sheet_write', 'inputSchema' => ['type' => 'object']], ['name' => 'changes_since', 'inputSchema' => ['type' => 'object']]]]],
            $what === 'a refused call' => ['error' => ['code' => 409, 'message' => 'stale']],
            default => ['result' => ['content' => [['type' => 'text', 'text' => 'done']], 'changes' => [['handle' => 'cell:A1', 'kind' => 'updated']], '_meta' => ['revision' => 'answer']]],
        };

        return new Response(200, [], 'data: '.json_encode(['jsonrpc' => '2.0', 'id' => $frame['id']] + $answer, JSON_THROW_ON_ERROR)."\n\n");
    });
    $manager = new HumanPlusManager(timedTransport('stream', $relay, 200), $store, TrustPolicy::allowing(['sheet_write', 'changes_since']), new ResultGuard);
    $store->put(timedAttachment()->withRevision(SurfaceRevision::observed('first', 'an earlier call')));
    try {
        $got = $what === 'the changes'
            ? $manager->changesSince('session:one', 'surface_timed')->changes[0]->handle
            : $manager->call('session:one', 'surface_timed', 'sheet_write');
    } catch (SurfaceChangedUnderYou $e) {
        $got = $e::class;
    }

    return [$got, $store->get('surface_timed')?->revision?->token];
}

const LIST_FRAME = ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list'];

it('ends a stream that only sends comments at the limit', function (): void {
    $reads = 0;
    $relay = new TimedRelay(answer: function (RequestInterface $request) use (&$reads): ?Response {
        return $request->getMethod() === 'POST' ? null : new Response(200, [], FnStream::decorate(Utils::streamFor(''), [
            'eof' => function () use (&$reads): bool {
                return $reads >= 40;
            },
            'read' => function () use (&$reads): string {
                $reads++;
                Clock::$ahead += 5;

                return ": still here\n\n";
            },
        ]));
    });

    expect(fn () => timedTransport('stream', $relay, 30)->exchange(timedAttachment(), LIST_FRAME))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($reads)->toBe(6);
});

it('counts the first request of an exchange towards the limit', function (string $kind): void {
    $relay = new TimedRelay(['POST tools/list' => 20]);
    timedTransport($kind, $relay, 30)->exchange(timedAttachment(), LIST_FRAME);

    expect($relay->sent[1]['timeout'])->toBeGreaterThan(9.0)->toBeLessThanOrEqual(10.0);
})->with(['stream', 'polling']);

it('sends no further request when the first one took the whole limit', function (string $kind, string $message): void {
    $relay = new TimedRelay(['POST tools/list' => 31]);

    expect(fn () => timedTransport($kind, $relay, 30)->exchange(timedAttachment(), LIST_FRAME))->toThrow(HumanPlusException::class, $message);
    expect($relay->names())->toBe(['POST tools/list']);
})->with(['stream' => ['stream', RELAY_TIMED_OUT], 'polling' => ['polling', 'before the exchange timed out']]);

it('returns an answer that is slow but inside the limit', function (string $kind): void {
    $relay = new TimedRelay(['POST tools/list' => 10, 'GET tools/list' => 15]);

    expect(timedTransport($kind, $relay, 30)->exchange(timedAttachment(), LIST_FRAME)['id'])->toBe(7);
})->with(['stream', 'polling']);

it('lets an open stream stay silent for the time that is left, or for the shorter time the client sets', function (array $client, int $expected): void {
    $relay = new TimedRelay(['POST tools/list' => 20]);
    timedTransport('stream', $relay, 30, $client)->exchange(timedAttachment(), LIST_FRAME);

    expect($relay->sent[1]['read_timeout'])->toBe($expected);
})->with(['not set' => [[], 10], 'shorter' => [['read_timeout' => 3], 3], 'longer' => [['read_timeout' => 90], 10]]);

it('never gives a poll a limit that has run out', function (): void {
    $relay = new TimedRelay(['POST tools/list' => 29.9]);
    Clock::$pauseAt = 29.0;

    expect(timedTransport('polling', $relay, 30)->exchange(timedAttachment(), LIST_FRAME)['id'])->toBe(7);
    expect($relay->sent[1]['timeout'])->toBeGreaterThan(0.0);
});

it('sends no request whose limit has run out', function (): void {
    $relay = new TimedRelay;
    $endpoint = new RelayEndpoint($relay->client(), ['127.0.0.1'], 30, [1], allowUnverifiedEgress: true);

    expect(fn () => $endpoint->get(timedAttachment(), 'outbox', [], ['timeout' => -0.5]))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($relay->sent)->toBe([]);
});

it('keeps 0 as no limit on the stream', function (): void {
    $relay = new TimedRelay(['POST tools/list' => 500, 'GET tools/list' => 500]);

    expect(timedTransport('stream', $relay, 0)->exchange(timedAttachment(), LIST_FRAME)['id'])->toBe(7);
    expect(array_column($relay->sent, 'timeout'))->toBe([0.0, 0.0]);
});

it('does not follow a redirect after the limit', function (string $method): void {
    $requests = 0;
    $relay = new TimedRelay(['POST tools/list' => 31, 'POST detach' => 31], function () use (&$requests): Response {
        return ++$requests === 1 ? new Response(307, ['Location' => '/elsewhere']) : new Response(202);
    });
    $transport = timedTransport('stream', $relay, 30);

    expect(fn () => $method === 'detach' ? $transport->detach(timedAttachment()) : $transport->notify(timedAttachment(), LIST_FRAME))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($requests)->toBe(1);
})->with(['notify', 'detach']);

it('does not call a tool when the tool list came after the limit', function (): void {
    $relay = new TimedRelay(['GET tools/list' => 60]);

    expect(fn () => timedManager(timedTransport('stream', $relay, 30), lockingStore()[0])->call('session:one', 'surface_timed', 'sheet_write'))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($relay->names())->not->toContain('POST tools/call');
});

it('does not call a tool after the lock on the attachment has ended', function (string $kind): void {
    // Each exchange is inside its own limit; together they outlast the lock of 255 seconds.
    $relay = new TimedRelay(['GET initialize' => 130, 'GET tools/list' => 125]);

    expect(fn () => timedManager(timedTransport($kind, $relay, 200), lockingStore()[0])->call('session:one', 'surface_timed', 'sheet_write'))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($relay->names())->toBe(['POST initialize', 'GET initialize', 'POST notifications/initialized', 'POST tools/list', 'GET tools/list']);
})->with(['stream', 'polling']);

it('gives the call of a tool its whole window even when the lock has less time left', function (): void {
    $relay = new TimedRelay(['GET initialize' => 130, 'GET tools/list' => 113]);
    timedManager(timedTransport('stream', $relay, 200), lockingStore()[0])->call('session:one', 'surface_timed', 'sheet_write');
    $call = array_values(array_filter($relay->sent, fn (array $sent): bool => $sent['name'] === 'POST tools/call'));

    expect($call)->toHaveCount(1);
    expect($call[0]['timeout'])->toBeGreaterThan(190.0)->toBeLessThanOrEqual(200.0);
});

it('follows a redirect of a posted message only while a whole request still fits into the lock', function (int $before, int $expected): void {
    $requests = 0;
    $relay = new TimedRelay(answer: function () use (&$requests): Response {
        return ++$requests === 1 ? new Response(307, ['Location' => '/elsewhere']) : new Response(202);
    });
    $transport = timedTransport('stream', $relay, 30);
    [$store] = lockingStore();
    try {
        $store->lock('surface_timed', function () use ($transport, $before): void {
            Clock::$ahead += $before;
            $transport->notify(timedAttachment(), LIST_FRAME);
        });
    } catch (HumanPlusException $e) {
        expect($e->getMessage())->toBe(RELAY_TIMED_OUT);
    }

    expect($requests)->toBe($expected);
})->with(['200 seconds in' => [200, 2], '240 seconds in' => [240, 1]]);

it('sends nothing after the lock has ended', function (string $what): void {
    $relay = new TimedRelay;
    $transport = $what === 'exchange with curl'
        ? new SsePostRelayTransport($relay->client(), ['127.0.0.1'], 30, allowedRelayPorts: [1], allowUnverifiedEgress: true, useNativeCurl: true)
        : timedTransport($what === 'polling' ? 'polling' : 'stream', $relay, 30);
    [$store] = lockingStore();

    expect(fn () => $store->lock('surface_timed', function () use ($transport, $what): void {
        Clock::$ahead += 254;
        match ($what) {
            'notify' => $transport->notify(timedAttachment(), LIST_FRAME),
            'detach' => $transport->detach(timedAttachment()),
            default => $transport->exchange(timedAttachment(), LIST_FRAME),
        };
    }))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($relay->sent)->toBe([]);
})->with(['exchange', 'polling', 'notify', 'detach', 'exchange with curl']);

it('starts no request for the answer after the lock has ended', function (float $post, array $sent, string $kind): void {
    $relay = new TimedRelay(['POST tools/list' => $post]);
    [$store] = lockingStore();
    $got = $error = null;
    try {
        $got = $store->lock('surface_timed', function () use ($kind, $relay): array {
            Clock::$ahead += 230;

            return timedTransport($kind, $relay, 30)->exchange(timedAttachment(), LIST_FRAME);
        });
    } catch (HumanPlusException $e) {
        $error = $e->getMessage();
    }

    expect($relay->names())->toBe($sent);
    expect($error)->toBe(count($sent) === 1 ? RELAY_TIMED_OUT : null);
    expect($got === null)->toBe(count($sent) === 1);
})->with([
    'the lock ends during the POST' => [25.0, ['POST tools/list']],
    'the lock lasts longer than the POST' => [15.0, ['POST tools/list', 'GET tools/list']],
])->with(['stream', 'polling']);

it('opens no native stream after the lock has ended, also without a limit', function (int $ahead, bool $opened): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
    $transport = new SsePostRelayTransport(new Client, ['127.0.0.1'], 0, allowedRelayPorts: [$port], allowUnverifiedEgress: true, useNativeCurl: true);
    $attachment = new SurfaceAttachment('surface_timed', 'session:one', new SurfaceInvitation("http://127.0.0.1:{$port}", 'demo_001', 'a-made-up-relay-token', 'sheet:budget', 'Budget', true), new Participant('agent:prism', 'Prism', '#7c3aed'), 'php_0123456789abcdef');
    [$store] = lockingStore();

    expect(fn () => $store->lock('surface_timed', function () use ($ahead, $transport, $attachment): void {
        // The lock ends at 253 seconds.
        Clock::$ahead += $ahead;
        $transport->exchange($attachment, LIST_FRAME);
    }))->toThrow(HumanPlusException::class);
    $connected = [$listener];
    $none = [];
    expect(stream_select($connected, $none, $none, 1))->toBe($opened ? 1 : 0);
})->with(['the lock has ended' => [254, false], 'the lock is held' => [10, true]]);

it('starts no further poll after the lock has ended', function (): void {
    $relay = new TimedRelay(['GET tools/list' => 10], fn (RequestInterface $request): ?Response => $request->getMethod() === 'POST' ? null : new Response(200, [], '{"frames":[]}'));
    [$store] = lockingStore();

    expect(fn () => $store->lock('surface_timed', function () use ($relay): void {
        Clock::$ahead += 235;
        timedTransport('polling', $relay, 100)->exchange(timedAttachment(), LIST_FRAME);
    }))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    // They start at 235 and 245 seconds, and the lock ends at 253.
    expect($relay->names())->toBe(['POST tools/list', 'GET tools/list', 'GET tools/list']);
});

it('forgets the end of a lock when it is released', function (): void {
    $relay = new TimedRelay;
    [$store] = lockingStore();
    $store->lock('surface_timed', fn (): null => null);
    Clock::$ahead += 300;
    timedTransport('stream', $relay, 30)->notify(timedAttachment(), LIST_FRAME);

    expect($relay->names())->toBe(['POST tools/list']);
});

it('keeps the end of the outer lock when a second lock on the same attachment is released', function (bool $throws): void {
    $relay = new TimedRelay;
    $transport = timedTransport('stream', $relay, 30);
    [$outer] = lockingStore();
    [$inner] = lockingStore();

    expect(fn () => $outer->lock('surface_timed', function () use ($transport, $inner, $throws): void {
        try {
            $inner->lock('surface_timed', fn (): null => $throws ? throw new LogicException('failed inside') : null);
        } catch (LogicException) {
        }
        Clock::$ahead += 254;
        $transport->notify(timedAttachment(), LIST_FRAME);
    }))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($relay->sent)->toBe([]);

    $transport->notify(timedAttachment(), LIST_FRAME);
    expect($relay->sent)->toHaveCount(1);
})->with(['it finishes' => [false], 'it throws' => [true]]);

it('uses the earlier end while a second lock on the same attachment is held', function (): void {
    $relay = new TimedRelay;
    [$outer] = lockingStore();
    [$inner] = lockingStore();

    expect(fn () => $outer->lock('surface_timed', function () use ($relay, $inner): void {
        Clock::$ahead += 200;
        $inner->lock('surface_timed', function () use ($relay): void {
            Clock::$ahead += 54;
            timedTransport('stream', $relay, 30)->notify(timedAttachment(), LIST_FRAME);
        });
    }))->toThrow(HumanPlusException::class, RELAY_TIMED_OUT);
    expect($relay->sent)->toBe([]);
});

it('leaves the attachment open when its end came after the lock, and ends it at the next call', function (int $status, string $exception, AttachmentState $state): void {
    $late = true;
    // A preamble consumes the lock; on the first call the tool-list exchange (inside its own limit) then ends after the lock.
    $relay = new TimedRelay(['GET initialize' => 130], function (RequestInterface $request, array $frame) use (&$late, $status): ?Response {
        if ($request->getMethod() === 'POST' || $frame['method'] !== 'tools/list') {
            return null;
        }
        Clock::$ahead += $late ? 130 : 0;
        $late = false;

        return new Response($status);
    });
    [$store] = lockingStore();
    $manager = timedManager(timedTransport('stream', $relay, 200), $store);
    $call = fn (): string => $manager->call('session:one', 'surface_timed', 'sheet_write');

    expect($call)->toThrow($exception);
    expect($store->get('surface_timed')?->state)->toBe(AttachmentState::Attached);
    expect($call)->toThrow($exception);
    expect($store->get('surface_timed')?->state)->toBe($state);

    $sent = count($relay->sent);
    expect($call)->toThrow(HumanPlusException::class, 'create a new attachment');
    expect($relay->sent)->toHaveCount($sent);
})->with([
    'unauthorized' => [401, AttachmentUnauthorized::class, AttachmentState::Unauthorized],
    'gone' => [410, SurfaceUnavailable::class, AttachmentState::SurfaceUnavailable],
]);

it('stores a detach also when the relay answered after the lock', function (): void {
    [$store] = lockingStore();
    timedManager(timedTransport('stream', new TimedRelay(['POST detach' => 260]), 200), $store)->detach('session:one', 'surface_timed');

    expect($store->get('surface_timed')?->state)->toBe(AttachmentState::Detached);
});

it('does not store a late detach over an attachment that another worker has ended', function (): void {
    [$store] = lockingStore();
    $relay = new TimedRelay(['POST detach' => 260], function () use ($store): null {
        anotherWorkerStores($store, timedAttachment()->transition(AttachmentState::SurfaceUnavailable));

        return null;
    });

    expect(fn () => timedManager(timedTransport('stream', $relay, 200), $store)->detach('session:one', 'surface_timed'))->toThrow(HumanPlusException::class, 'changed while this worker was acting');
    expect($store->get('surface_timed')?->state)->toBe(AttachmentState::SurfaceUnavailable);
});

it('returns an answer that came after the lock and does not store its revision', function (string $what, string $expected): void {
    [$got, $stored] = answeredAfter(true, $what);

    expect($got)->toContain($expected);
    expect($stored)->toBe('newer');
})->with(['a call' => ['a call', 'done'], 'a refused call' => ['a refused call', 'SurfaceChangedUnderYou'], 'the changes' => ['the changes', 'cell:A1']]);

it('stores the revision of an answer that came inside the lock', function (string $what, string $expected, ?string $revision): void {
    [$got, $stored] = answeredAfter(false, $what);

    expect($got)->toContain($expected);
    expect($stored)->toBe($revision);
})->with(['a call' => ['a call', 'done', 'answer'], 'a refused call' => ['a refused call', 'SurfaceChangedUnderYou', null], 'the changes' => ['the changes', 'cell:A1', 'answer']]);

it('holds the lock for 255 seconds unless told otherwise', function (array $more, int $held, int $free): void {
    [$store, $cache] = lockingStore(...$more);
    Carbon::setTestNow('2026-01-01 00:00:00');
    $another = fn (): bool => $cache->getStore()->lock('prism-human-plus:lock:surface_timed', 1)->get();

    $store->lock('surface_timed', function () use ($another, $held, $free): void {
        Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00')->addSeconds($held));
        expect($another())->toBeFalse();
        Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00')->addSeconds($free));
        expect($another())->toBeTrue();
    });
})->with(['default' => [[], 254, 256], '600' => [[600], 599, 601], 'the smallest' => [[45], 44, 46]]);

it('refuses a lock shorter than 45 seconds', function (int $seconds): void {
    expect(fn () => lockingStore($seconds))->toThrow(InvalidArgumentException::class, 'at least 45 seconds');
})->with([44, 0, -1]);

it('works with a store that tells nothing about its lock', function (): void {
    $relay = new TimedRelay(['GET initialize' => 25, 'GET tools/list' => 25]);

    expect(timedManager(timedTransport('stream', $relay, 30), new InMemoryAttachmentStore)->call('session:one', 'surface_timed', 'sheet_write'))->toContain('done');
});
