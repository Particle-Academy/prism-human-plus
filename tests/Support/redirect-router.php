<?php

declare(strict_types=1);

/*
 * Router for the loopback servers in RedirectLoopback.
 *
 * Records every request it receives (one JSON line each, one character per
 * byte, because JSON holds no other bytes than UTF-8) and answers from a
 * rules file the test rewrites between calls, so a test can say "this path
 * answers 307 with that Location" without restarting the server.
 */

$log = (string) getenv('REDIRECT_LOOPBACK_LOG');
$config = (string) getenv('REDIRECT_LOOPBACK_CONFIG');

$text = static fn (string $bytes): string => mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');

try {
    $headers = [];
    foreach (getallheaders() as $name => $value) {
        $headers[$text((string) $name)] = $text($value);
    }

    $line = json_encode([
        'method' => $text($_SERVER['REQUEST_METHOD'] ?? ''),
        'uri' => $text($_SERVER['REQUEST_URI'] ?? ''),
        'headers' => $headers,
        'body' => $text((string) file_get_contents('php://input')),
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

    if (@file_put_contents($log, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException('The line could not be written.');
    }
} catch (Throwable $e) {
    // Without this file the test would read a request that is not in the log as one that was never sent.
    file_put_contents($log.'.failed', $e->getMessage()."\n", FILE_APPEND);

    throw $e;
}

$rules = is_file($config) ? json_decode((string) file_get_contents($config), true) : null;
$rules = is_array($rules) ? $rules : [];

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

foreach ($rules['redirects'] ?? [] as $rule) {
    if (str_contains($path, (string) $rule['match'])) {
        http_response_code((int) $rule['status']);
        header('Location: '.str_replace('{host}', (string) ($_SERVER['HTTP_HOST'] ?? ''), (string) $rule['location']));

        return true;
    }
}

http_response_code(200);
header('Content-Type: '.($rules['contentType'] ?? 'application/json'));
echo $rules['body'] ?? '{}';

return true;
