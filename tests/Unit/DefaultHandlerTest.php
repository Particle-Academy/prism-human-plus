<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Utils;
use Prism\HumanPlus\Transport\DefaultHandler;
use Psr\Http\Message\RequestInterface;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * The time limit for the response headers applies to a client with Guzzle's own default handler.
 * These tests go red when a Guzzle version builds or changes that handler in a way the package does not recognise.
 */

/** The handler under the middleware of a client, the way the package gets it. */
function handlerOf(Client $client): callable
{
    $stack = clone $client->getConfig()['handler'];
    $found = null;
    $stack->push(static function (callable $handler) use (&$found): callable {
        return $found = $handler;
    });
    $stack->resolve();

    return $found;
}

/** Guzzle's default handler, put together by hand from the parts that are given. */
function handlerFrom(CurlMultiHandler $multi = new CurlMultiHandler, CurlHandler $single = new CurlHandler): callable
{
    $stream = new StreamHandler;
    $curl = Proxy::wrapSync($multi, $single);

    // Guzzle 8 does not have this layer.
    return Proxy::wrapStreaming(method_exists(Proxy::class, 'wrapTlsFallback') ? Proxy::wrapTlsFallback($curl, $stream) : $curl, $stream);
}

// The version stands in the name, so that every run shows which Guzzle it was.
it('knows the default handler of Guzzle '.InstalledVersions::getPrettyVersion('guzzlehttp/guzzle').', new and used', function (): void {
    $server = RedirectLoopback::start('127.0.0.1');
    try {
        $client = new Client(['timeout' => 10]);
        $seen = ['new' => DefaultHandler::is(handlerOf($client))];
        $client->post($server->origin().'/buffered', ['body' => 'one']);
        $seen['after a buffered request'] = DefaultHandler::is(handlerOf($client));
        $client->get($server->origin().'/streamed', ['stream' => true])->getBody()->getContents();
        $seen['after a streamed request'] = DefaultHandler::is(handlerOf($client));
        $client->getAsync($server->origin().'/async')->wait();
        $seen['after an asynchronous request'] = DefaultHandler::is(handlerOf($client));
        $requests = array_map(static fn (array $request): string => $request['uri'].' '.($request['headers']['Connection'] ?? 'curl'), $server->requests());
    } finally {
        $server->stop();
    }

    // PHP's own HTTP reader asks for the connection to be closed; curl does not. So each request took the way it is named for.
    expect($requests)->toBe(['/buffered curl', '/streamed close', '/async curl'])
        ->and($seen)->toBe(['new' => true, 'after a buffered request' => true, 'after a streamed request' => true, 'after an asynchronous request' => true]);
});

it('takes no other handler for the default one', function (Closure $handler): void {
    // The same parts without a setting are recognised, so a refusal below comes from the setting.
    expect(DefaultHandler::is(handlerFrom()))->toBeTrue()
        ->and(DefaultHandler::is($handler()))->toBeFalse();
})->with([
    'a mock' => [fn (): callable => new MockHandler],
    'an own handler' => [fn (): callable => static fn (RequestInterface $request, array $options): PromiseInterface => Create::promiseFor(new Response)],
    'an own handler within Guzzle\'s' => [fn (): callable => Proxy::wrapStreaming(handlerFrom(), new MockHandler)],
    'the default one with another waiting time' => [fn (): callable => handlerFrom(multi: new CurlMultiHandler(['select_timeout' => 0.5]))],
    'the default one with its own factory' => [fn (): callable => handlerFrom(single: new CurlHandler(['handle_factory' => new CurlFactory(7)]))],
    'the default one with a limit on connections' => [fn (): callable => Utils::chooseHandler(['max_host_connections' => 2])],
]);
