<?php

declare(strict_types=1);

/**
 * A relay on 127.0.0.1 that writes down in which order it sees the GET, the
 * POST and its own final answer to the GET, for EgressProxyTest.
 *
 * php order-server.php <log file> [certificate and key file]
 *
 * The same port is the relay and the proxy; the first line of the log names it
 * twice. With a certificate a connection starts with a tunnel, then TLS. Without
 * one the relay sends an interim answer (103) before the final one. It looks
 * for another connection for half a second before it answers the GET.
 */
[, $log, $certificate] = [...$argv, null];
$server = stream_socket_server('tcp://127.0.0.1:0');
$port = substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
file_put_contents($log, "{$port} {$port}\n");
$note = static fn (string $line): int|false => file_put_contents($log, $line."\n", FILE_APPEND);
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
$posted = false;

/** Takes one connection as far as its request, and answers a POST. Gives the socket back when it was the GET. */
$take = static function (float $seconds) use ($server, $certificate, $head, $note, &$posted): mixed {
    $socket = @stream_socket_accept($server, $seconds);
    if ($socket === false) {
        return null;
    }
    stream_set_timeout($socket, 5);
    if ($certificate !== null) {
        $head($socket);
        fwrite($socket, "HTTP/1.1 200 Connection established\r\n\r\n");
        // The relay asks for no certificate of the client. The client still checks this one.
        stream_context_set_option($socket, ['ssl' => ['local_cert' => $certificate, 'verify_peer' => false]]);
        if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
            $note('without TLS');

            return null;
        }
    }
    $request = $head($socket);
    if (str_starts_with($request, 'GET ')) {
        $note('GET');

        return $socket;
    }
    if (str_starts_with($request, 'POST ')) {
        $left = preg_match('/^Content-Length:\s*(\d+)/im', $request, $length) === 1 ? (int) $length[1] : 0;
        while ($left > 0 && ($body = fread($socket, $left)) !== false && $body !== '') {
            $left -= strlen($body);
        }
        $note('POST');
        fwrite($socket, "HTTP/1.1 202 Accepted\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($socket);
        $posted = true;
    }

    return null;
};

$get = null;
$until = microtime(true) + 10;
while ($get === null && microtime(true) < $until) {
    $get = $take(1);
}
if ($get === null) {
    exit(1);
}
if ($certificate === null) {
    fwrite($get, "HTTP/1.1 103 Early Hints\r\nLink: </events>; rel=preload\r\n\r\n");
}
$take(0.5);
$note('final answer to GET');
@fwrite($get, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
while (! $posted && microtime(true) < $until) {
    $take(1);
}
@fwrite($get, "data: {\"jsonrpc\":\"2.0\",\"id\":7,\"result\":{\"ok\":true}}\n\n");
fclose($get);
