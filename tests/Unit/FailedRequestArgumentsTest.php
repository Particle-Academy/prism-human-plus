<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\RelayEndpoint;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;

/*
 * PHP can keep the arguments of every call in an exception, and an error report may show them. The relay token in the
 * Authorization header is an argument of the request, so it must not be in the ones a failed request leaves behind.
 */

const HEADER_TOKEN = 'first-half-9876543210-second-half';

/** @return list<string> where the token stands in the text or array arguments of any frame, earlier exceptions included */
function framesWithTheToken(?Throwable $failure): array
{
    $found = [];
    $look = function (mixed $value, string $at) use (&$look, &$found): void {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $look($item, $at.'.'.$key);
            }
        } elseif (is_string($value) && str_contains(rawurldecode($value), HEADER_TOKEN)) {
            $found[] = $at;
        }
    };
    for (; $failure !== null; $failure = $failure->getPrevious()) {
        foreach ($failure->getTrace() as $frame) {
            foreach ($frame['args'] ?? [] as $position => $argument) {
                $look($argument, $frame['function'].'#'.$position);
            }
        }
    }

    return $found;
}

beforeEach(function (): void {
    $this->ignoreArguments = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArguments);
});

it('keeps the token of the header out of the arguments of a failed request', function (string $call, Closure $answer, string $message): void {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($call === 'post' ? [$answer] : [new Response(200, [], '{}'), $answer]))]);
    $attachment = new SurfaceAttachment('surface_1', 'session:one', new SurfaceInvitation('http://127.0.0.1:8443', 'demo_001', HEADER_TOKEN, 'sheet:one', 'Demo', true), new Participant('agent:one', 'One', '#000000'), 'client_x');
    $rules = ['allowedRelayPorts' => [8443], 'allowUnverifiedEgress' => true, 'authMode' => 'bearer'];
    $failure = null;

    try {
        match ($call) {
            'post' => (new RelayEndpoint($client, ['127.0.0.1'], 5, ...$rules))->post($attachment, 'inbox', ['id' => 7]),
            'long poll' => (new LongPollRelayTransport($client, ['127.0.0.1'], 5, ...$rules))->exchange($attachment, ['id' => 7]),
            'stream' => (new SsePostRelayTransport($client, ['127.0.0.1'], 5, ...$rules))->exchange($attachment, ['id' => 7]),
        };
    } catch (HumanPlusException $e) {
        $failure = $e;
    }

    $places = framesWithTheToken($failure);

    expect(ini_get('zend.exception_ignore_args'))->toBe('0')
        ->and($failure?->getMessage())->toContain($message)
        ->and(array_merge(...array_column($failure?->getTrace() ?? [], 'args')))->toContain($call === 'post' ? 'inbox' : ($call === 'stream' ? 'events' : 'outbox'))
        ->and($places)->toBe([], 'The token stands in '.implode(', ', $places));
})->with([
    'post' => ['post'],
    'long poll' => ['long poll'],
    'stream' => ['stream'],
])->with([
    'the relay cannot be reached' => [fn (RequestInterface $request) => throw new ConnectException('no route', $request), 'request failed'],
    'a redirect that is refused' => [fn () => new Response(307, ['Location' => 'http://127.0.0.1:8444/other']), 'different origin'],
    'an error status' => [fn () => new Response(500), 'HTTP 500'],
]);

it('keeps the token of the address out of the arguments when a redirect option is refused', function (): void {
    $client = new Client(['curl' => [CURLOPT_FOLLOWLOCATION => true]]);
    $attachment = new SurfaceAttachment('surface_1', 'session:one', new SurfaceInvitation('http://127.0.0.1:8443', 'demo_001', HEADER_TOKEN, 'sheet:one', 'Demo', true), new Participant('agent:one', 'One', '#000000'), 'client_x');
    $failure = null;

    try {
        (new RelayEndpoint($client, ['127.0.0.1'], 5, allowedRelayPorts: [8443], allowUnverifiedEgress: true))->get($attachment, 'outbox');
    } catch (HumanPlusException $e) {
        $failure = $e;
    }

    expect($failure)->not->toBeNull()
        ->and(framesWithTheToken($failure))->toBe([]);
});

it('finds the token where it is an argument, so the test above can fail', function (): void {
    $send = fn (string $url, array $options) => throw new RuntimeException('x', 0, new LogicException('y'));
    $failure = null;
    try {
        $send('http://127.0.0.1/?token='.HEADER_TOKEN, ['headers' => ['Authorization' => 'Bearer '.HEADER_TOKEN]]);
    } catch (RuntimeException $e) {
        $failure = $e;
    }

    expect(framesWithTheToken($failure))->toHaveCount(4);
});
