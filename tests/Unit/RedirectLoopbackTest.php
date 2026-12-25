<?php

declare(strict_types=1);

require_once __DIR__.'/../Support/RedirectLoopback.php';

it('records every request with the bytes it arrived with', function (): void {
    $server = RedirectLoopback::start('127.0.0.1');
    $value = 'a'.implode('', array_map(chr(...), range(0x80, 0xFF))).'z';
    $body = implode('', array_map(chr(...), range(0x00, 0xFF)));

    try {
        $connection = stream_socket_client("tcp://127.0.0.1:{$server->port}", timeout: 5);
        stream_set_timeout($connection, 5);
        fwrite($connection, "POST /any HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Bytes: {$value}\r\nContent-Type: application/octet-stream\r\nContent-Length: 256\r\nConnection: close\r\n\r\n{$body}");
        $answer = stream_get_contents($connection);
        fclose($connection);

        expect($answer)->toStartWith('HTTP/1.1 200')
            ->and($server->requests())->toHaveCount(1)
            ->and($server->requests()[0]['headers']['X-Bytes'] ?? null)->toBe($value)
            ->and($server->requests()[0]['body'])->toBe($body)
            ->and($server->received())->toContain($value)
            ->and($server->received())->toContain($body);
    } finally {
        $server->stop();
    }
});

it('does not take a request it could not record for one that was never sent', function (): void {
    $server = RedirectLoopback::start('127.0.0.1');
    $log = (new ReflectionProperty($server, 'log'))->getValue($server);

    try {
        // A folder in the place of the log: nothing can be written to it.
        unlink($log);
        mkdir($log);
        file_get_contents($server->origin().'/any', false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));

        expect(fn () => $server->requests())->toThrow(RuntimeException::class, 'could not record')
            ->and(fn () => $server->received())->toThrow(RuntimeException::class, 'could not record');
    } finally {
        @rmdir($log);
        $server->stop();
    }
});
