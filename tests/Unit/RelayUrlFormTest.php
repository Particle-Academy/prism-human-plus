<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Exceptions\AttachmentUnauthorized;
use Prism\HumanPlus\Transport\LongPollRelayTransport;
use Prism\HumanPlus\Transport\SsePostRelayTransport;
use Psr\Http\Message\RequestInterface;

/*
 * The relay URL that is checked is the URL that is used. Two readers of one URL can see two hosts in it, so a URL
 * they could read in different ways is refused. The rows are the same in the TypeScript and Python packages.
 */

/**
 * One notification to this relay URL, with every rule about the address of a relay left on.
 *
 * @param  list<int>  $ports
 * @return array{sent: list<string>, error: string|null}
 */
function notifiedAt(string $url, string $class, array $ports = [443], string $host = 'relay.example.com', bool $loopback = false): array
{
    $sent = [];
    $client = new Client(['handler' => HandlerStack::create(function (RequestInterface $request) use (&$sent) {
        $sent[] = (string) $request->getUri();

        return Create::promiseFor(new Response(202));
    })]);
    $error = null;
    try {
        $invitation = new SurfaceInvitation($url, 'demo_001', str_repeat('a', 32), 'sheet:one', 'Demo', $loopback);
        (new $class($client, [$host], allowedRelayPorts: $ports, allowUnverifiedEgress: true))->notify(
            new SurfaceAttachment('surface_1', 'session:one', $invitation, new Participant('agent:one', 'One', '#000000'), 'php_worker_1'),
            ['jsonrpc' => '2.0', 'method' => 'ping'],
        );
    } catch (Throwable $e) {
        $error = $e::class;
    }

    return ['sent' => $sent, 'error' => $error];
}

dataset('both transports', [[SsePostRelayTransport::class], [LongPollRelayTransport::class]]);

it('sends nothing to a relay URL that can be read in two ways', function (string $url, string $class): void {
    $seen = notifiedAt($url, $class);

    expect($seen['sent'])->toBe([])
        ->and($seen['error'])->toBeIn([InvalidArgumentException::class, AttachmentUnauthorized::class]);
})->with([
    'a backslash before another host' => 'https://relay.example.com\\@other.example.net/x',
    'a backslash in the path' => 'https://relay.example.com/a\\b',
    'a tab in the host' => "https://relay.exam\tple.com",
    'a line feed in the host' => "https://relay.exam\nple.com",
    'a carriage return in the host' => "https://relay.exam\rple.com",
    'a tab in the path' => "https://relay.example.com/a\tb",
    'a line feed in the path' => "https://relay.example.com/a\nb",
    'a line feed at the end' => "https://relay.example.com\n",
    'a space at the end' => 'https://relay.example.com/a ',
    'a space in the path' => 'https://relay.example.com/a b',
    'a NUL byte in the path' => "https://relay.example.com/a\0b",
    'DEL in the path' => "https://relay.example.com/a\x7Fb",
    'a no-break space in the path' => "https://relay.example.com/a\u{A0}b",
    'an ideographic space in the path' => "https://relay.example.com/a\u{3000}b",
    'an empty query' => 'https://relay.example.com?',
    'an empty query after a path' => 'https://relay.example.com/a?',
    'an empty fragment' => 'https://relay.example.com#',
    'an empty user' => 'https://@relay.example.com',
    // PHP refuses the last two for their host as well.
    'a percent-encoded host' => 'https://%72elay.example.com',
    'no slashes before the host' => 'https:relay.example.com',
])->with('both transports');

it('uses the relay URL that was checked', function (string $url, string $used, string $class): void {
    $seen = notifiedAt($url, $class);

    expect($seen['error'])->toBeNull()
        ->and($seen['sent'])->toHaveCount(1)
        ->and($seen['sent'][0])->toStartWith($used.'/demo_001/inbox?');
})->with([
    'a host' => ['https://relay.example.com', 'https://relay.example.com'],
    'a slash at the end' => ['https://relay.example.com//', 'https://relay.example.com'],
    'a path' => ['https://relay.example.com/Fancy/relay-v1/', 'https://relay.example.com/Fancy/relay-v1'],
    'capitals in the host' => ['https://Relay.Example.com/a', 'https://relay.example.com/a'],
    'the port of https' => ['https://relay.example.com:443/a', 'https://relay.example.com/a'],
    'a path with an encoded space, an at sign and a colon' => ['https://relay.example.com/a%20b/c@d:e', 'https://relay.example.com/a%20b/c@d:e'],
])->with('both transports');

it('checks http without a port as port 80', function (string $url, array $ports, bool $sent, string $class): void {
    $seen = notifiedAt($url, $class, $ports, '127.0.0.1', true);

    expect(count($seen['sent']))->toBe($sent ? 1 : 0)
        ->and($seen['error'] === null)->toBe($sent);
})->with([
    'only 443 is declared' => ['http://127.0.0.1', [443], false],
    '80 is declared' => ['http://127.0.0.1', [80], true],
    'the port is in the URL' => ['http://127.0.0.1:8080', [8080], true],
])->with('both transports');
