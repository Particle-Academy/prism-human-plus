<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\RelayEndpoint;
use Psr\Http\Message\RequestInterface;

/**
 * The answer to one get(), and every request that was sent for it, when the relay redirects once.
 *
 * @param  array<string, mixed>  $setting  the injected client's redirect setting
 * @return array{0: ?Response, 1: list<RequestInterface>}
 */
function redirectedTo(string $location, array $setting = []): array
{
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response(307, ['Location' => $location]), new Response(200, [], '{}')]));
    $stack->push(Middleware::history($sent));
    $client = new Client(['handler' => $stack, ...($setting === [] ? [] : ['allow_redirects' => $setting])]);

    try {
        $response = (new RelayEndpoint($client, ['relay.example.com'], allowUnverifiedEgress: true))->get(relayAttachment(), 'outbox', []);
    } catch (HumanPlusException|GuzzleException) {
        $response = null;
    }

    return [$response, array_column($sent, 'request')];
}

it('asks for the address a redirect names, whichever way its accents are written', function (string $location, string $address): void {
    [, $sent] = redirectedTo($location);

    expect($sent)->toHaveCount(2)->and((string) $sent[1]->getUri())->toBe('https://relay.example.com'.$address);
})->with([
    'as UTF-8' => ["/\u{E9}t\u{E9}", '/%C3%A9t%C3%A9'],
    'percent-encoded' => ['/%C3%A9t%C3%A9', '/%C3%A9t%C3%A9'],
    'both' => ["/\u{E9}t%C3%A9?q=\u{E9}", '/%C3%A9t%C3%A9?q=%C3%A9'],
]);

it('asks for no other address when the one a redirect names is not valid UTF-8', function (): void {
    [, $sent] = redirectedTo("/\xE9t\xE9");

    // Guzzle's older URI class reads it as no address and asks the first one again; newer ones refuse it.
    expect(array_unique(array_map(fn ($request): string => (string) $request->getUri(), $sent)))->toHaveCount(1);
});

it('does not use the other redirect settings of the client', function (array $setting): void {
    [$response, $sent] = redirectedTo('/moved', $setting);

    expect($response?->getStatusCode())->toBe(200)
        ->and($response?->hasHeader('X-Guzzle-Redirect-History'))->toBeFalse()
        ->and($sent)->toHaveCount(2)
        ->and($sent[1]->hasHeader('Referer'))->toBeFalse();
})->with([
    'track_redirects' => [['track_redirects' => true]],
    'referer' => [['referer' => true]],
    'protocols' => [['protocols' => ['http']]],
]);
