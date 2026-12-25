<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\RelayEndpoint;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * The redirect setting of the client an application injects, also when that client is a decorator around Guzzle's.
 * It can turn relay redirects off or lower their number. It never raises the number, and never allows another origin.
 */

/** A decorator that passes every request on, and answers getConfig() as it is told to. */
function decoratedClient(Client $inner, Closure $config): ClientInterface
{
    return new class($inner, $config) implements ClientInterface
    {
        public function __construct(private Client $inner, private Closure $config) {}

        public function send(RequestInterface $request, array $options = []): ResponseInterface
        {
            return $this->inner->send($request, $options);
        }

        public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
        {
            return $this->inner->sendAsync($request, $options);
        }

        public function request(string $method, $uri, array $options = []): ResponseInterface
        {
            return $this->inner->request($method, $uri, $options);
        }

        public function requestAsync(string $method, $uri, array $options = []): PromiseInterface
        {
            return $this->inner->requestAsync($method, $uri, $options);
        }

        public function getConfig(?string $option = null)
        {
            return ($this->config)($option);
        }
    };
}

/**
 * How many requests one get() sends when the relay redirects $hops times, and whether it ends with an answer.
 *
 * @param  array<string, mixed>  $setting  options of the application's client
 * @param  array<string, mixed>  $given  options of this one get()
 * @return array{0: int, 1: bool}
 */
function relayRequests(array $setting, int $hops, string $location = '/moved', array $given = [], ?Closure $config = null, string $wrapped = 'decorator', bool $followRedirects = true): array
{
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([...array_fill(0, $hops, new Response(307, ['Location' => $location])), new Response(200, [], '{}')]));
    $stack->push(Middleware::history($sent));
    $client = new Client(['handler' => $stack, ...$setting]);
    if ($wrapped === 'decorator') {
        $client = decoratedClient($client, $config ?? fn (?string $option) => $client->getConfig($option));
    }
    $endpoint = new RelayEndpoint($client, ['relay.example.com'], allowUnverifiedEgress: true, followRedirects: $followRedirects);

    try {
        $endpoint->get(relayAttachment(), 'outbox', [], $given);
    } catch (HumanPlusException) {
        return [count($sent), false];
    }

    return [count($sent), true];
}

dataset('injected clients', ['Guzzle\'s own' => ['plain'], 'a decorator' => ['decorator']]);

it('keeps the redirect setting of the injected client', function (array $setting, int $hops, int $requests, bool $answered, string $wrapped): void {
    expect(relayRequests($setting, $hops, wrapped: $wrapped))->toBe([$requests, $answered]);
})->with([
    'none' => [[], 1, 2, true],
    'off' => [['allow_redirects' => false], 1, 1, false],
    'max 1 and two redirects' => [['allow_redirects' => ['max' => 1]], 2, 2, false],
    'max 0' => [['allow_redirects' => ['max' => 0]], 1, 1, false],
    'true and five redirects' => [['allow_redirects' => true], 5, 6, true],
    'true and six redirects' => [['allow_redirects' => true], 6, 6, false],
    'an array without max' => [['allow_redirects' => ['strict' => true]], 5, 6, true],
])->with('injected clients');

it('does not let the injected client allow more', function (int $hops, string $location, int $requests, string $wrapped): void {
    expect(relayRequests(['allow_redirects' => ['max' => 50]], $hops, $location, wrapped: $wrapped))->toBe([$requests, false]);
})->with([
    'a sixth redirect' => [6, '/moved', 6],
    'another origin' => [1, 'https://other.example.com/moved', 1],
])->with('injected clients');

it('puts what the caller passes before the setting of the client', function (mixed $own, mixed $given, int $hops, int $requests, bool $answered, string $wrapped): void {
    expect(relayRequests(['allow_redirects' => $own], $hops, given: ['allow_redirects' => $given], wrapped: $wrapped))->toBe([$requests, $answered]);
})->with([
    'on before off' => [false, true, 1, 2, true],
    'off before on' => [true, false, 1, 1, false],
    'max 3 before max 1' => [['max' => 1], ['max' => 3], 3, 4, true],
])->with('injected clients');

it('sends as usual when the client does not tell its setting', function (Closure $config): void {
    expect(relayRequests([], 1, config: $config))->toBe([2, true])
        ->and(relayRequests([], 6, config: $config))->toBe([6, false])
        ->and(relayRequests([], 1, config: $config, followRedirects: false))->toBe([1, false]);
})->with([
    'it throws' => [fn () => throw new RuntimeException('not here')],
    'nothing' => [fn () => null],
    'a text' => [fn () => 'no'],
    'an object' => [fn () => new stdClass],
    'an array without it' => [fn () => ['timeout' => 1]],
]);
