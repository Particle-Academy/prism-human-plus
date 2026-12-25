<?php

declare(strict_types=1);

/**
 * A relay and an egress proxy on 127.0.0.1, for EgressProxyTest.
 *
 * php egress-server.php <log file> [certificate and key file]
 *
 * Writes `<relay port> <proxy port>` as the first line of the log, then one
 * line for each request: the way it came, a space and its method. The proxy
 * answers in the relay's place, so nothing is passed on. With a certificate the
 * relay speaks TLS, and the proxy opens a tunnel first (`proxy CONNECT`).
 */
[, $log, $certificate] = [...$argv, null];
$listen = static function (): mixed {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

    return $server !== false ? $server : throw new RuntimeException($error);
};
$port = static fn (mixed $server): string => substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
$head = static function (mixed $socket): string {
    $text = '';
    while (! str_ends_with($text, "\r\n\r\n")) {
        $byte = fread($socket, 1);
        if ($byte === false || $byte === '') {
            return '';
        }
        $text .= $byte;
    }

    return $text;
};
$tls = static function (mixed $socket) use ($certificate): bool {
    stream_context_set_option($socket, 'ssl', 'local_cert', $certificate);
    // No client certificate is asked for, and PHP takes about two seconds a connection to prepare for one.
    stream_context_set_option($socket, 'ssl', 'verify_peer', false);

    return stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
};

$relay = $listen();
$proxy = $listen();
file_put_contents($log, $port($relay).' '.$port($proxy)."\n");
$note = static fn (string $line): int|false => file_put_contents($log, $line."\n", FILE_APPEND);
$frame = "data: {\"jsonrpc\":\"2.0\",\"id\":7,\"result\":{\"ok\":true}}\n\n";
$posted = false;
$stream = null;
$until = microtime(true) + 20;

// One connection after another. The native path can open its second one early; that one waits here until the first has its headers.
while (microtime(true) < $until) {
    $read = [$relay, $proxy];
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 200_000) < 1) {
        continue;
    }
    $server = reset($read);
    $socket = @stream_socket_accept($server, 0);
    if ($socket === false) {
        continue;
    }
    stream_set_timeout($socket, 5);
    $way = $server === $proxy ? 'proxy' : 'direct';
    if ($way === 'proxy' && $certificate !== null) {
        if (! str_starts_with($head($socket), 'CONNECT ')) {
            $note('proxy without a tunnel');
            fclose($socket);

            continue;
        }
        $note('proxy CONNECT');
        fwrite($socket, "HTTP/1.1 200 Connection established\r\n\r\n");
    }
    if ($certificate !== null && ! @$tls($socket)) {
        $note($way.' without TLS');
        fclose($socket);

        continue;
    }
    $request = $head($socket);
    if ($request === '') {
        fclose($socket);

        continue;
    }
    $method = strstr($request, ' ', true);
    $note($way.' '.$method);
    if ($method === 'GET') {
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
        $stream = $socket;
    } else {
        $left = preg_match('/^Content-Length:\s*(\d+)/im', $request, $length) === 1 ? (int) $length[1] : 0;
        while ($left > 0 && ($body = fread($socket, $left)) !== false && $body !== '') {
            $left -= strlen($body);
        }
        fwrite($socket, "HTTP/1.1 202 Accepted\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($socket);
        $posted = true;
    }
    if ($posted && $stream !== null) {
        @fwrite($stream, $frame);
        fclose($stream);
        $stream = null;
        $posted = false;
    }
}
