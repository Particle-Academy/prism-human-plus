<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Transport\RelayEndpoint;
use Psr\Http\Message\RequestInterface;

/*
 * The relay token as it is sent. A token read from a file often ends in a line break. One that cannot stand in a header
 * is refused before any request, without being shown. In the query string it is percent-encoded, so nothing is refused.
 */

const RELAY_TOKEN = 'first-half-0123456789-second-half';

function tokenAttachment(#[SensitiveParameter] string $token): SurfaceAttachment
{
    return new SurfaceAttachment('surface_1', 'session:one', new SurfaceInvitation('http://127.0.0.1:8443', 'demo_001', $token, 'sheet:one', 'Demo', true), new Participant('agent:one', 'One', '#000000'), 'client_x');
}

function tokenEndpoint(callable $handler, string $authMode): RelayEndpoint
{
    return new RelayEndpoint(new Client(['handler' => $handler]), ['127.0.0.1'], allowedRelayPorts: [8443], allowUnverifiedEgress: true, authMode: $authMode);
}

/** @return array{0: list<string>, 1: ?HumanPlusException} what was sent as the token, and the failure */
function sentRelayToken(#[SensitiveParameter] string $token, string $authMode): array
{
    $sent = [];
    $endpoint = tokenEndpoint(function (RequestInterface $request) use (&$sent, $authMode) {
        parse_str($request->getUri()->getQuery(), $query);
        $sent[] = $authMode === 'bearer' ? $request->getHeaderLine('Authorization') : $query['token'];

        return Create::promiseFor(new Response(200, [], '{}'));
    }, $authMode);

    try {
        $endpoint->post(tokenAttachment($token), 'inbox', ['a' => 1]);
    } catch (HumanPlusException $failure) {
        return [$sent, $failure];
    }

    return [$sent, null];
}

it('sends the token without white space around it', function (string $before, string $after): void {
    $token = $before.RELAY_TOKEN.$after;

    expect(sentRelayToken($token, 'bearer')[0])->toBe(['Bearer '.RELAY_TOKEN])
        ->and(sentRelayToken($token, 'query')[0])->toBe([RELAY_TOKEN])
        ->and(tokenEndpoint(fn () => null, 'bearer')->curlAuthHeaders(tokenAttachment($token)))->toBe(['Authorization: Bearer '.RELAY_TOKEN]);
})->with([
    'nothing' => ['', ''],
    'a line feed after it' => ['', "\n"],
    'a carriage return and a line feed after it' => ['', "\r\n"],
    'a space after it' => ['', ' '],
    'a space before it' => [' ', ''],
    'a line feed before it' => ["\n", ''],
]);

it('sends a token with a tab, a space or an accent inside as it is', function (string $inside): void {
    $token = str_replace('-second', $inside.'second', RELAY_TOKEN);

    expect(sentRelayToken($token, 'bearer')[0])->toBe(['Bearer '.$token])
        ->and(sentRelayToken($token, 'query')[0])->toBe([$token]);
})->with(['a tab' => "\t", 'a space' => ' ', 'an accent' => 'é']);

it('refuses a token that cannot stand in a header, sends nothing and does not show it', function (string $inside): void {
    $token = str_replace('-second', $inside.'second', RELAY_TOKEN);
    [$sent, $failure] = sentRelayToken($token, 'bearer');

    expect($sent)->toBe([])
        ->and($failure?->getMessage())->toContain('cannot stand in a header')
        ->and((string) $failure)->not->toContain('first-ha')
        ->and(fn () => tokenEndpoint(fn () => null, 'bearer')->curlAuthHeaders(tokenAttachment($token)))->toThrow(HumanPlusException::class, 'cannot stand in a header');
})->with(['a line feed' => "\n", 'a carriage return' => "\r", 'a null character' => "\0", 'an escape character' => "\x1b", 'a delete character' => "\x7f"]);

it('sends the same token in the query string, percent-encoded', function (string $inside): void {
    $token = str_replace('-second', $inside.'second', RELAY_TOKEN);

    expect(sentRelayToken($token, 'query'))->toBe([[$token], null]);
})->with(['a line feed' => "\n", 'an escape character' => "\x1b"]);

it('keeps the token out of the arguments of a failed request', function (callable $answer, string $message): void {
    ini_set('zend.exception_ignore_args', '0');
    $endpoint = tokenEndpoint(HandlerStack::create($answer), 'query');
    $failure = null;
    try {
        $endpoint->post(tokenAttachment(RELAY_TOKEN), 'inbox', ['a' => 1]);
    } catch (HumanPlusException $e) {
        $failure = $e;
    }

    $strings = [];
    foreach ($failure?->getTrace() ?? [] as $frame) {
        foreach ($frame['args'] ?? [] as $argument) {
            is_string($argument) && $strings[] = $argument;
        }
    }

    expect($failure)->not->toBeNull()
        ->and($failure?->getMessage())->toContain($message)
        ->and($strings)->toContain('inbox')
        ->and(implode("\n", $strings))->not->toContain(RELAY_TOKEN);
})->with([
    'one that does not reach the relay' => [fn (RequestInterface $request) => Create::rejectionFor(new ConnectException('no route', $request)), 'request failed'],
    'a redirect that is refused' => [fn () => Create::promiseFor(new Response(307, ['Location' => 'http://127.0.0.1:8444/other'])), 'different origin'],
]);
