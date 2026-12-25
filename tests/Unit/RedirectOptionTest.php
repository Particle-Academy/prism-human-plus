<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\RelayEndpoint;
use Prism\HumanPlus\Transport\SsePostRelayTransport;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * curl and PHP's stream wrapper can follow redirects by themselves, below the point where this package checks them.
 * With Guzzle 7 the package refuses a client or a call with such an option. Guzzle 8 refuses the options itself.
 * Either way no request is made.
 */

/** @return array<string, mixed> */
function followingOption(string $option, mixed $value): array
{
    return $option === 'CURLOPT_FOLLOWLOCATION' ? ['curl' => [CURLOPT_FOLLOWLOCATION => $value]] : ['stream_context' => ['http' => ['follow_location' => $value]]];
}

function optionAttachment(string $origin): SurfaceAttachment
{
    return new SurfaceAttachment('surface_1', 'session:one', new SurfaceInvitation($origin, 'demo_001', str_repeat('t', 32), 'sheet:one', 'Demo', allowInsecureLoopback: true), new Participant('agent:one', 'One', '#000000'), 'php_worker_1');
}

it('sends nothing when the HTTP client is set to follow redirects by itself', function (string $way, string $option, string $handler, mixed $redirects = null): void {
    $relay = RedirectLoopback::start('127.0.0.1');
    $elsewhere = RedirectLoopback::start('127.0.0.2');

    try {
        $relay->answer([['match' => '/demo_001/', 'status' => 307, 'location' => $elsewhere->origin().'/landed']]);
        $given = [...followingOption($option, true), ...($redirects === null ? [] : ['allow_redirects' => $redirects])];
        $client = new Client([
            ...($handler === 'stream handler' ? ['handler' => HandlerStack::create(new StreamHandler)] : []),
            ...($way === 'options of get' ? [] : $given),
        ]);
        $rules = ['allowedRelayPorts' => [$relay->port], 'allowUnverifiedEgress' => true];
        $endpoint = new RelayEndpoint($client, ['127.0.0.1'], 5, ...$rules);
        $attachment = optionAttachment($relay->origin());
        $message = '';

        try {
            match ($way) {
                'stream' => (new SsePostRelayTransport($client, ['127.0.0.1'], 5, ...$rules))->exchange($attachment, ['id' => 7]),
                'long poll' => (new LongPollRelayTransport($client, ['127.0.0.1'], 5, ...$rules))->exchange($attachment, ['id' => 7]),
                'notify' => (new SsePostRelayTransport($client, ['127.0.0.1'], 5, ...$rules))->notify($attachment, ['method' => 'any']),
                'get' => $endpoint->get($attachment, 'outbox'),
                'options of get' => $endpoint->get($attachment, 'outbox', [], $given),
            };
        } catch (HumanPlusException $e) {
            $message = $e->getMessage();
        }

        expect($elsewhere->requests())->toBe([])
            ->and($relay->requests())->toBe([])
            ->and($message)->toBe(ClientInterface::MAJOR_VERSION < 8
                ? "The HTTP client is set to follow redirects by itself, with the option {$option}. Remove that option and use `allow_redirects` instead. The request was not sent."
                : 'Fancy relay request failed (InvalidArgumentException).');
    } finally {
        $relay->stop();
        $elsewhere->stop();
    }
})->with([
    'curl option, curl, stream' => ['stream', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, long poll' => ['long poll', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, notify' => ['notify', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, get' => ['get', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, options of get' => ['options of get', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, stream handler' => ['get', 'CURLOPT_FOLLOWLOCATION', 'stream handler'],
    'stream option, stream handler, stream' => ['stream', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, stream handler, get' => ['get', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, stream handler, options of get' => ['options of get', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, curl' => ['get', 'stream_context.http.follow_location', 'curl'],
    'curl option with redirects off' => ['get', 'CURLOPT_FOLLOWLOCATION', 'curl', false],
    'stream option with redirects off' => ['get', 'stream_context.http.follow_location', 'stream handler', false],
    'curl option with one redirect allowed' => ['options of get', 'CURLOPT_FOLLOWLOCATION', 'curl', ['max' => 1]],
]);

/** The options that reach the handler for one get(), or null when nothing is sent. */
function optionsAtTheHandler(array $client, array $given = [], bool $followRedirects = true): ?array
{
    $seen = null;
    $http = new Client([...$client, 'handler' => function ($request, array $options) use (&$seen) {
        $seen = $options;

        return Create::promiseFor(new Response(200, [], '{}'));
    }]);
    try {
        (new RelayEndpoint($http, ['relay.example.com'], ...['allowUnverifiedEgress' => true, ...($followRedirects ? [] : ['followRedirects' => false])]))->get(relayAttachment(), 'outbox', [], $given);
    } catch (HumanPlusException) {
    }

    return $seen;
}

it('leaves these options as the application gave them', function (array $given): void {
    foreach ([[$given, []], [[], $given]] as [$client, $call]) {
        $seen = optionsAtTheHandler($client, $call);

        expect(array_intersect_key($seen ?? [], ['curl' => 1, 'stream_context' => 1]))->toBe($given)
            ->and($seen['allow_redirects']['max'] ?? null)->toBe(5);
    }
})->with([
    'other curl options' => [['curl' => [CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_CAINFO => 'ca.pem']]],
    'other options of the stream wrapper' => [['stream_context' => ['http' => ['request_fulluri' => true], 'ssl' => ['cafile' => 'ca.pem']]]],
    'the curl option, false' => [['curl' => [CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_FOLLOWLOCATION => false]]],
    'the curl option, 0' => [['curl' => [CURLOPT_FOLLOWLOCATION => 0]]],
    'the option of the stream wrapper, 0' => [['stream_context' => ['http' => ['follow_location' => 0]]]],
]);

it('reads the options as Guzzle merges them', function (): void {
    $following = followingOption('CURLOPT_FOLLOWLOCATION', true);
    $other = ['curl' => [CURLOPT_TCP_KEEPALIVE => 1]];

    // The options of one call replace the whole array of the client.
    expect(optionsAtTheHandler($following, $other)['curl'] ?? null)->toBe($other['curl'])
        ->and(RelayEndpoint::followedByHandler($other + $following, 7))->toBeNull()
        ->and(RelayEndpoint::followedByHandler($following + $other, 7))->toBe('CURLOPT_FOLLOWLOCATION');
});

it('names the option that follows redirects by itself', function (array $options, ?string $name): void {
    expect(RelayEndpoint::followedByHandler($options, 7))->toBe($name)
        ->and(RelayEndpoint::followedByHandler($options, 8))->toBeNull();
})->with([
    'curl, true' => [['curl' => [52 => true]], 'CURLOPT_FOLLOWLOCATION'],
    'curl, 1' => [['curl' => [52 => 1]], 'CURLOPT_FOLLOWLOCATION'],
    'curl, text' => [['curl' => [52 => '1']], 'CURLOPT_FOLLOWLOCATION'],
    'curl, another way to follow' => [['curl' => [52 => 2]], 'CURLOPT_FOLLOWLOCATION'],
    'stream wrapper, 1' => [['stream_context' => ['http' => ['follow_location' => 1]]], 'stream_context.http.follow_location'],
    'stream wrapper, true' => [['stream_context' => ['http' => ['follow_location' => true]]], 'stream_context.http.follow_location'],
    'curl, false' => [['curl' => [52 => false]], null],
    'curl, the text 0' => [['curl' => [52 => '0']], null],
    'curl, null' => [['curl' => [52 => null]], null],
    'no array' => [['curl' => 'x', 'stream_context' => 'y'], null],
    'no array inside' => [['stream_context' => ['http' => 'y']], null],
    'nothing' => [[], null],
]);

it('uses the number curl has for the option', function (): void {
    expect(CURLOPT_FOLLOWLOCATION)->toBe(52);
});

it('refuses such an option also when relay redirects are turned off', function (): void {
    $seen = optionsAtTheHandler(followingOption('CURLOPT_FOLLOWLOCATION', true), followRedirects: false);

    // Guzzle 8 refuses the option in its own handler, which this test replaces.
    ClientInterface::MAJOR_VERSION < 8
        ? expect($seen)->toBeNull()
        : expect($seen['allow_redirects'] ?? null)->toBeFalse();
});
