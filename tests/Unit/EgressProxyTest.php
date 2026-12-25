<?php

declare(strict_types=1);

/** A certificate for `localhost` that signs itself, with its key, made for one test. */
function certificateForLocalhost(string $directory): string
{
    $config = $directory.'/openssl.cnf';
    file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nsubjectAltName = DNS:localhost\nbasicConstraints = critical,CA:TRUE\n");
    $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'x509_extensions' => 'ext'];
    $key = openssl_pkey_new($options);
    $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
    openssl_x509_export(openssl_csr_sign($request, null, $key, 1, $options), $certificate);
    openssl_pkey_export($key, $private, null, $options);
    file_put_contents($directory.'/localhost.pem', $certificate.$private);

    return $directory.'/localhost.pem';
}

/**
 * One exchange in a process of its own. $variable names the relay as exempt;
 * without $configured the proxy is named by the environment instead of `egressProxy`.
 *
 * @return array{outcome: string, requests: list<string>}
 */
function exchangeThroughProxy(string $scheme, string $path, ?string $variable, bool $configured = true, string $fixture = 'egress-server.php'): array
{
    $directory = sys_get_temp_dir().'/egress-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $log = $directory.'/requests.log';
    $certificate = $scheme === 'https' ? [certificateForLocalhost($directory)] : [];
    $environment = array_filter(getenv(), static fn (string $name): bool => preg_match('/_proxy$/i', $name) !== 1, ARRAY_FILTER_USE_KEY);
    $files = static fn (string $name): array => [0 => ['pipe', 'r'], 1 => ['file', "{$directory}/{$name}.out", 'w'], 2 => ['file', "{$directory}/{$name}.err", 'w']];
    $quiet = ['-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED)];
    $server = proc_open([PHP_BINARY, ...$quiet, __DIR__.'/../fixtures/'.$fixture, $log, ...$certificate], $files('server'), $pipes, null, $environment);
    try {
        $until = microtime(true) + 10;
        while (! str_ends_with($ports = is_file($log) ? (string) file_get_contents($log) : '', "\n")) {
            if (microtime(true) >= $until) {
                throw new RuntimeException('The fixture server did not start: '.file_get_contents($directory.'/server.err'));
            }
            usleep(20_000);
        }
        [$relayPort, $proxyPort] = explode(' ', trim($ports));
        $origin = $scheme === 'https' ? "https://localhost:{$relayPort}" : "http://127.0.0.1:{$relayPort}";
        if ($variable !== null) {
            $environment[$variable] = '127.0.0.1,localhost';
        }
        if (! $configured) {
            $environment["{$scheme}_proxy"] = 'http://127.0.0.1:'.$proxyPort;
        }
        // The native path has no option for a certificate; curl takes it from PHP's settings, `openssl.cafile` before `curl.cainfo`.
        // In quotes, because PHP reads a `~` in a bare value as an operator, and a short Windows name (`RUNNER~1`) has one.
        $trust = $certificate === [] ? [] : ['-d', 'openssl.cafile="'.$certificate[0].'"', '-d', 'curl.cainfo="'.$certificate[0].'"'];
        $client = proc_open([PHP_BINARY, ...$quiet, ...$trust, __DIR__.'/../fixtures/egress-client.php', $origin, $configured ? $proxyPort : 'none', $path, ...$certificate], $files('client'), $pipes, null, $environment);
        $until = microtime(true) + 15;
        while (proc_get_status($client)['running'] && microtime(true) < $until) {
            usleep(20_000);
        }
        proc_terminate($client);
        proc_close($client);
        $lines = explode("\n", trim((string) file_get_contents($log)));

        return ['outcome' => (string) file_get_contents($directory.'/client.out'), 'requests' => array_slice($lines, 1)];
    } finally {
        proc_terminate($server);
        proc_close($server);
        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }
}

it('sends every request of an exchange through the egress proxy', function (string $scheme, string $path, ?string $variable): void {
    $seen = exchangeThroughProxy($scheme, $path, $variable);
    $requests = $seen['requests'];
    sort($requests);

    expect($requests)->toBe($scheme === 'https'
        ? ['proxy CONNECT', 'proxy CONNECT', 'proxy GET', 'proxy POST']
        : ['proxy GET', 'proxy POST'], json_encode($seen, JSON_THROW_ON_ERROR))
        ->and($seen['outcome'])->toBe('returned');
})->with(['http', 'https'])->with(['default', 'native'])->with([
    'no exemption' => [null],
    'NO_PROXY' => ['NO_PROXY'],
    'no_proxy' => ['no_proxy'],
]);

it('leaves the environment in force on the native path without an egress proxy', function (?string $variable, string $way): void {
    $seen = exchangeThroughProxy('http', 'native', $variable, configured: false);
    $requests = $seen['requests'];
    sort($requests);

    expect($requests)->toBe(["{$way} GET", "{$way} POST"])
        ->and($seen['outcome'])->toBe('returned');
})->with([
    'no exemption' => [null, 'proxy'],
    'an exemption' => ['NO_PROXY', 'direct'],
]);

it('sends the native POST only after the final answer of the relay to the GET', function (string $scheme): void {
    $seen = exchangeThroughProxy($scheme, 'native', null, fixture: 'order-server.php');

    expect($seen['requests'])->toBe(['GET', 'final answer to GET', 'POST'], json_encode($seen, JSON_THROW_ON_ERROR))
        ->and($seen['outcome'])->toBe('returned');
})->with([
    'through a tunnel, which the proxy confirms first' => ['https'],
    'with an interim answer first' => ['http'],
]);
