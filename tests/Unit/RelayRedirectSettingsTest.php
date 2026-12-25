<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\RelayEndpoint;

/*
 * What a followed redirect keeps of the application's own `allow_redirects`,
 * on the client it injects or in the options of one get().
 */

/**
 * Sends one request through a client with this redirect setting. The relay answers with a redirect, then with 200.
 *
 * @return list<string> every request that was sent, as "METHOD path body"
 */
function redirectedRequests(array $setting, int $status, string $location, string $method = 'POST', bool $perRequest = false): array
{
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response($status, ['Location' => $location]), new Response(200, [], '{}')]));
    $stack->push(Middleware::tap(function ($request) use (&$sent): void {
        $sent[] = trim($request->getMethod().' '.$request->getUri()->getPath().' '.$request->getBody());
    }));
    $client = new Client(['handler' => $stack, ...($perRequest ? [] : ['allow_redirects' => $setting])]);
    $endpoint = new RelayEndpoint($client, ['127.0.0.1'], allowedRelayPorts: [8443], allowUnverifiedEgress: true, authMode: 'bearer');
    $attachment = new SurfaceAttachment('surface_x', 'session:one', new SurfaceInvitation('http://127.0.0.1:8443', 'demo_001', str_repeat('a', 32), 'sheet:budget', 'Budget', true), new Participant('agent:prism', 'Prism', '#7c3aed'), 'client_x');

    try {
        $method === 'POST' ? $endpoint->post($attachment, 'inbox', ['a' => 1]) : $endpoint->get($attachment, 'outbox', [], $perRequest ? ['allow_redirects' => $setting] : []);
    } catch (HumanPlusException $refused) {
        $sent[] = $refused->getMessage();
    }

    return $sent;
}

const SAME_RELAY = 'http://127.0.0.1:8443/moved';
const OTHER_RELAY = 'http://127.0.0.2:8443/moved';
const NOT_FOLLOWED = 'Fancy relay redirected to a different origin; the redirect was not followed.';

it('sends a POST again after a 301 or 302 only when the application asked for strict redirects', function (array $setting, int $status, string $second): void {
    expect(redirectedRequests($setting, $status, SAME_RELAY))->toBe(['POST /demo_001/inbox {"a":1}', $second]);
})->with([
    'strict, 301' => [['strict' => true], 301, 'POST /moved {"a":1}'],
    'strict, 302' => [['strict' => true], 302, 'POST /moved {"a":1}'],
    'not strict, 301' => [['strict' => false], 301, 'GET /moved'],
    'not set, 302' => [['max' => 3], 302, 'GET /moved'],
    'strict, 303' => [['strict' => true], 303, 'GET /moved'],
]);

it('does not follow to another origin with strict redirects either', function (): void {
    expect(redirectedRequests(['strict' => true], 301, OTHER_RELAY))->toBe(['POST /demo_001/inbox {"a":1}', NOT_FOLLOWED]);
});

it('calls the application\'s on_redirect for a redirect it follows, once', function (string $method, bool $perRequest): void {
    $calls = [];
    $setting = ['on_redirect' => function ($request, $response, $next) use (&$calls): void {
        $calls[] = $request->getUri()->getPath().' '.$response->getStatusCode().' '.$next;
    }];
    $sent = redirectedRequests($setting, 307, SAME_RELAY, $method, $perRequest);

    expect($sent)->toHaveCount(2)
        ->and($calls)->toBe([($method === 'POST' ? '/demo_001/inbox' : '/demo_001/outbox').' 307 '.SAME_RELAY]);
})->with(['post' => ['POST', false], 'get' => ['GET', false], 'the options of one get' => ['GET', true]]);

it('does not call the application\'s on_redirect for a redirect it refuses', function (): void {
    $calls = 0;
    $setting = ['on_redirect' => function () use (&$calls): void {
        $calls++;
    }];

    expect(redirectedRequests($setting, 307, OTHER_RELAY))->toBe(['POST /demo_001/inbox {"a":1}', NOT_FOLLOWED])
        ->and($calls)->toBe(0);
});

it('stops when the application\'s on_redirect throws', function (): void {
    $setting = ['on_redirect' => fn () => throw new LogicException('stop here')];

    expect(fn (): array => redirectedRequests($setting, 307, SAME_RELAY))->toThrow(LogicException::class, 'stop here');
});
