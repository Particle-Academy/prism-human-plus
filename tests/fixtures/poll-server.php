<?php

declare(strict_types=1);

/**
 * A relay on 127.0.0.1 for PollByteLimitTest. The poll path names the answer.
 *
 * php poll-server.php <file that gets the port>
 */
/** One frame for the id 7, padded with spaces, as a gzip text made piece by piece. */
$packed = static function (int $size): string {
    $frame = '{"id":7,"result":{"ok":true}';
    $deflate = deflate_init(ZLIB_ENCODING_GZIP);
    $text = deflate_add($deflate, $frame, ZLIB_NO_FLUSH);
    for ($left = $size - strlen($frame) - 1; $left > 0; $left -= 1048576) {
        $text .= deflate_add($deflate, str_repeat(' ', min($left, 1048576)), ZLIB_NO_FLUSH);
    }

    return $text.deflate_add($deflate, '}', ZLIB_FINISH);
};
$huge = $packed(200 * 1048576);
$small = $packed(100000);

$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1], substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1));

while (($socket = @stream_socket_accept($server, 60)) !== false) {
    $head = '';
    while (! str_contains($head, "\r\n\r\n") && ($bytes = fread($socket, 8192)) !== false && $bytes !== '') {
        $head .= $bytes;
    }
    $gzip = "Content-Encoding: gzip\r\n";
    if (preg_match('~^POST /post-(slow|silent)/|/(slow|silent)[?]~', $head, $held) === 1) {
        // The headers, and then a byte every half second, or nothing, for eight seconds.
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 1000\r\nConnection: close\r\n\r\n");
        for ($i = 0; $i < 16 && (end($held) === 'silent' || @fwrite($socket, ' ') !== false); $i++) {
            usleep(500000);
        }
        fclose($socket);

        continue;
    }
    [$status, $more, $body] = match (true) {
        str_starts_with($head, 'POST /post-huge/') => ['202 Accepted', $gzip, $huge],
        str_starts_with($head, 'POST /post-plain/') => ['202 Accepted', '', str_repeat(' ', 100 * 1048576)],
        str_starts_with($head, 'POST ') => ['202 Accepted', '', '{}'],
        str_contains($head, '/huge?') => ['200 OK', $gzip, $huge],
        str_contains($head, '/refused?') => ['401 Unauthorized', $gzip, $huge],
        str_contains($head, '/moved?') => ['302 Found', "Location: /small?\r\n", '{"id":7,"result":"the answer of the redirect"}'],
        str_contains($head, '/events?') => ['200 OK', '', 'data: {"id":7,"result":{"ok":true}}'."\n\n"],
        default => ['200 OK', $gzip, $small],
    };
    // The client may stop reading at any time.
    @fwrite($socket, "HTTP/1.1 {$status}\r\n{$more}Content-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    @fclose($socket);
}
