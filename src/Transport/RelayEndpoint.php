<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Transport;

use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Exceptions\AttachmentUnauthorized;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Exceptions\SurfaceRevisionRejected;
use Prism\HumanPlus\Exceptions\SurfaceUnavailable;
use Prism\HumanPlus\Support\LockWindow;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use Stringable;
use Throwable;

/**
 * The relay's address, its egress policy, and every check that stands between
 * an invitation and an outbound request.
 *
 * ## Why this is a class and not a trait
 *
 * There are now two transports — {@see SsePostRelayTransport} and
 * {@see LongPollRelayTransport} — and they differ in exactly one respect: how
 * they wait for the correlated response. Everything before that is identical
 * and is the part that matters if it is wrong: the URL shape, the host and
 * port allow-lists, the resolved-address check, the egress proxy requirement,
 * the auth mode, and how a 401 is told apart from a 410.
 *
 * **Two copies of an SSRF guard is one guard and one liability.** They would
 * not drift on the day the second was written; they would drift the third time
 * someone fixed a bug in one of them. So the guard is a collaborator both
 * transports compose, there is one implementation to review, and the suite runs
 * the same corpus of hostile invitations through both bindings — because a
 * check that exists in one transport and not the other is precisely the failure
 * a per-transport test cannot see.
 *
 * Nothing here is transport-specific. If a third transport arrives it inherits
 * the whole policy by construction rather than by remembering to.
 */
final readonly class RelayEndpoint
{
    /** The most redirects a relay request follows, whatever was asked for. */
    public const MAX_REDIRECTS = 5;

    /**
     * What a relay URL never holds, because two readers of the URL can disagree about it: a control character, white
     * space, a backslash, a query or fragment (also an empty one), or an @ before the path. The same in all three
     * languages. A text that is not UTF-8 is refused too.
     */
    private const TWO_READINGS = '~[\x{00}-\x{20}\x{5C}?#\x{7F}-\x{A0}\x{1680}\x{2000}-\x{200D}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]|^[^/]*//[^/]*@~u';

    private const TIMED_OUT = 'Fancy relay timed out before the correlated response arrived.';

    /** curl's number for it, written out so that ext-curl is not required. */
    private const CURLOPT_FOLLOWLOCATION = 52;

    /**
     * @param  list<string>  $allowedRelayHosts
     * @param  list<int>  $allowedRelayPorts
     * @param  bool  $followRedirects  False turns relay redirects off for every
     *                                 request, whatever the client or the
     *                                 caller says. Use it when the injected
     *                                 client is a decorator without a
     *                                 getConfig() that tells its redirect
     *                                 setting.
     * @param  int  $maxAnswerBytes  How large the answer to a POST may be. It
     *                               holds while the answer is read and unpacked.
     */
    public function __construct(
        private ClientInterface $http,
        private array $allowedRelayHosts,
        private int $timeoutSeconds = 30,
        private array $allowedRelayPorts = [443],
        private ?string $egressProxy = null,
        private bool $allowUnverifiedEgress = false,
        private string $authMode = 'query',
        private bool $followRedirects = true,
        private int $maxAnswerBytes = 262144,
    ) {}

    /**
     * POST a JSON frame to one of the relay's paths, and assert the relay is
     * still live before returning.
     *
     * @param  array<string, mixed>|null  $frame
     * @param  array<string, string>  $extra
     */
    public function post(
        SurfaceAttachment $attachment,
        string $path,
        ?array $frame = null,
        array $extra = [],
        bool $detach = false,
    ): ResponseInterface {
        $this->assertLockHoldsRequest($attachment);
        $deadline = self::deadline($this->timeoutSeconds);
        $lockEnd = LockWindow::endOf($attachment->id);
        // The lock is a START gate: a POST can begin a tool, so none begins once
        // the lock has ended and another worker may be at the attachment. One
        // that begins in time keeps its whole window, so a reply arriving within
        // timeoutSeconds lands on this request even at or after the lock end —
        // receiving a reply late is not sending late, and a client's own retry
        // middleware is not provoked into delivering the frame a second time.
        $url = $this->url($attachment, $path, $extra);
        self::assertLockHeld($attachment);
        $timeout = $deadline === null ? $this->timeoutSeconds : self::timeLeft($deadline);
        $answer = new AnswerBuffer($this->maxAnswerBytes);
        $options = [
            ...$answer->options($this->clientOptions()),
            'http_errors' => false,
            'headers' => $this->headers($attachment, $frame === null ? [] : ['Content-Type' => 'application/json']),
            ...$this->networkOptions(),
            // A redirect sends the frame again from the top, so a hop must not
            // begin unless a whole request still fits before the lock ends.
            ...$this->redirectRule($url, [], self::earlier($deadline, $lockEnd === null ? null : $lockEnd - $this->timeoutSeconds)),
            'timeout' => $timeout,
        ];

        if ($frame !== null) {
            $options['body'] = self::encode($frame);
        }

        $response = $answer->during(fn (): ResponseInterface => $this->send('POST', $url, $options, $deadline));
        $this->assertLive($response, $detach);

        return $response;
    }

    /**
     * GET one of the relay's paths, and assert the relay is still live.
     *
     * @param  array<string, string>  $extra
     * @param  array<string, mixed>  $options  Merged after the defaults, so a
     *                                         caller can stream or override the
     *                                         timeout. `allow_redirects` can turn
     *                                         redirects off or lower the hop
     *                                         limit (see redirectLimit()) but
     *                                         never widen them: whatever is
     *                                         followed stays same-origin.
     */
    public function get(SurfaceAttachment $attachment, string $path, array $extra = [], #[\SensitiveParameter] array $options = []): ResponseInterface
    {
        $this->assertLockHoldsRequest($attachment);
        $limit = $options['timeout'] ?? $this->timeoutSeconds;
        if (is_numeric($limit) && (float) $limit < 0) {
            // Time that has run out. 0 would mean no limit, and curl refuses a negative one together with the options after it.
            throw new HumanPlusException(self::TIMED_OUT);
        }
        $deadline = self::deadline($limit);
        $lockEnd = LockWindow::endOf($attachment->id);
        $url = $this->url($attachment, $path, $extra);
        // Also a START gate: once the lock has ended, another worker may be at
        // the attachment and reading its answers. A GET that began in time keeps
        // its own limit, so its answer can still arrive after the lock end.
        self::assertLockHeld($attachment);
        $bounded = $deadline === null || empty($options['stream']) ? null : BoundedStream::clientFor($this->http, $deadline);
        $response = $this->send('GET', $url, [
            'http_errors' => false,
            'headers' => $this->headers($attachment),
            ...$this->networkOptions(),
            ...$options,
            // After the caller's options, so a caller can turn redirects off
            // but never widen them.
            ...$this->redirectRule($url, $options, self::earlier($deadline, $lockEnd)),
            'timeout' => $deadline === null ? $limit : self::timeLeft($deadline),
            ...$this->readTimeout($options, $deadline),
        ], $deadline, $bounded);
        try {
            $this->assertLive($response);
        } catch (Throwable $e) {
            BoundedStream::end($response);
            throw $e;
        }

        return $response;
    }

    /**
     * Refuse a request whose lock could never have held it. A lock window
     * shorter than one request timeout is a configuration that cannot keep its
     * promise — another worker may take the attachment while a request this long
     * is still outstanding — so it is refused at the first request rather than
     * quietly truncating every exchange. Raise lockSeconds to at least
     * timeoutSeconds (plus the window's margin), or lower timeoutSeconds. There
     * is no shared place the two are configured, so the check is made here,
     * where the request timeout meets the lock the store wrote.
     */
    private function assertLockHoldsRequest(SurfaceAttachment $attachment): void
    {
        if ($this->timeoutSeconds > 0 && ! LockWindow::holds($attachment->id, $this->timeoutSeconds)) {
            throw new HumanPlusException(sprintf(
                'The Human+ lock on this attachment is shorter than the relay timeout of %d seconds, so a request could outlast it. Raise lockSeconds or lower timeoutSeconds. The request was not sent.',
                $this->timeoutSeconds,
            ));
        }
    }

    /** Called when the address has been looked up, which can take long, and right before the request. */
    private static function assertLockHeld(SurfaceAttachment $attachment): void
    {
        if (LockWindow::hasEnded($attachment->id)) {
            throw new HumanPlusException(self::TIMED_OUT);
        }
    }

    /** When a request with this limit has to be over, or null when it has none. A limit that is no number is left to the HTTP client. */
    private static function deadline(mixed $limit): ?float
    {
        return is_numeric($limit) && (float) $limit > 0 ? microtime(true) + (float) $limit : null;
    }

    private static function earlier(?float $one, ?float $other): ?float
    {
        return $one === null || $other === null ? $one ?? $other : min($one, $other);
    }

    /** The seconds until then, never 0, which would mean no limit. When nothing is left, nothing is sent. */
    private static function timeLeft(float $until): float
    {
        $left = $until - microtime(true);

        return $left >= 0.01 ? $left : throw new HumanPlusException(self::TIMED_OUT);
    }

    /**
     * How long a stream may stay silent: the time left, or the client's or the
     * caller's own `read_timeout` when that is shorter. In whole seconds,
     * because Guzzle 7 miscounts a fraction.
     *
     * @param  array<string, mixed>  $callerOptions
     * @return array{}|array{read_timeout: mixed}
     */
    private function readTimeout(#[\SensitiveParameter] array $callerOptions, ?float $deadline): array
    {
        if ($deadline === null || empty($callerOptions['stream'])) {
            return [];
        }
        $left = max(1, (int) ceil($deadline - microtime(true)));
        $own = ($callerOptions + $this->clientOptions())['read_timeout'] ?? null;

        return ['read_timeout' => is_numeric($own) && (float) $own > 0 && (float) $own < $left ? $own : $left];
    }

    /**
     * Send one request, and report anything the HTTP client could not complete
     * (an unreachable relay, a redirect loop, a Location that is malformed or
     * not http(s)) as a Human+ failure rather than a client exception.
     *
     * The client's exception is not chained: it carries the request, and in
     * query auth mode the request URL carries the relay token.
     *
     * @param  array<string, mixed>  $options
     */
    private function send(string $method, #[\SensitiveParameter] string $url, #[\SensitiveParameter] array $options, ?float $until, ?ClientInterface $bounded = null): ResponseInterface
    {
        try {
            /** @throws GuzzleException|InvalidArgumentException|HumanPlusException the last from the redirect check */
            return ($bounded ?? $this->http)->request($method, $url, $options);
        } catch (GuzzleException|InvalidArgumentException $e) {
            // curl counts in whole milliseconds, so it can end a little early.
            if ($until !== null && microtime(true) >= $until - 0.01) {
                throw new HumanPlusException(self::TIMED_OUT);
            }
            throw new HumanPlusException(sprintf('Fancy relay request failed (%s).', (new ReflectionClass($e))->getShortName()));
        } catch (HumanPlusException $e) {
            // A refused redirect is raised inside Guzzle, whose trace holds the URL. A subclass is the application's own.
            throw $e::class === HumanPlusException::class ? new HumanPlusException($e->getMessage()) : $e;
        }
    }

    /** @param array<string, string> $extra */
    public function url(SurfaceAttachment $attachment, string $path, array $extra = []): string
    {
        return $this->base($attachment).'/'.ltrim($path, '/').'?'.$this->query($attachment, $extra);
    }

    /**
     * The session-scoped base URL, AFTER every policy check has passed.
     *
     * Every check here answers a different question, and dropping any one of
     * them leaves a hole the others do not cover: the scheme and shape stop a
     * credentialed or query-bearing URL, the allow-lists stop a relay nobody
     * declared, and the resolved-address check stops a declared host that
     * points somewhere internal.
     */
    public function base(SurfaceAttachment $attachment): string
    {
        $given = $attachment->invitation->relayBaseUrl;
        $url = rtrim($given, '/');
        if ($this->egressProxy === null && ! $this->allowUnverifiedEgress) {
            throw new AttachmentUnauthorized('Human+ relay transport requires a trusted egress proxy; explicitly opt into unverified egress only for isolated local dogfooding.');
        }
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $insecureLoopback = $this->allowUnverifiedEgress && $scheme === 'http' && in_array($host, ['127.0.0.1', '::1', 'localhost'], true);
        if (preg_match(self::TWO_READINGS, $given) !== 0
            || ($scheme !== 'https' && ! $insecureLoopback)
            || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_PASS) !== null
            || parse_url($url, PHP_URL_QUERY) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null) {
            throw new AttachmentUnauthorized('Human+ relay URL must be credential-free HTTPS without query or fragment components.');
        }
        if (! in_array($host, array_map(strtolower(...), $this->allowedRelayHosts), true)) {
            throw new AttachmentUnauthorized(sprintf('Relay host [%s] is not declared by local Human+ policy.', $host));
        }
        $port = parse_url($url, PHP_URL_PORT) ?? ($scheme === 'http' ? 80 : 443);
        if (! is_int($port) || ! in_array($port, $this->allowedRelayPorts, true)) {
            throw new AttachmentUnauthorized(sprintf('Relay port [%s] is not declared by local Human+ policy.', (string) $port));
        }
        if (! $insecureLoopback) {
            $this->assertPublicHost($host);
        }

        return $url.'/'.rawurlencode($attachment->invitation->sessionId);
    }

    /** @param array<string, string> $extra */
    public function query(SurfaceAttachment $attachment, array $extra = []): string
    {
        $auth = $this->authMode === 'query' ? ['token' => $attachment->invitation->token] : [];

        return http_build_query([...$auth, 'client' => $attachment->clientId, ...$extra], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    public function headers(SurfaceAttachment $attachment, array $extra = []): array
    {
        if (! in_array($this->authMode, ['query', 'bearer'], true)) {
            throw new AttachmentUnauthorized('Human+ relay authentication mode must be query or bearer.');
        }

        return $this->authMode === 'bearer'
            ? ['Authorization' => $this->bearer($attachment), ...$extra]
            : $extra;
    }

    /**
     * Refused here, before any request: the HTTP client's own error would show
     * the token, and cURL would send what follows a line break as a header line
     * of its own.
     */
    private function bearer(SurfaceAttachment $attachment): string
    {
        $token = $attachment->invitation->token;
        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $token) === 1) {
            throw new HumanPlusException('The Human+ relay token holds a character that cannot stand in a header, such as a line break, so nothing was sent.');
        }

        return 'Bearer '.$token;
    }

    /**
     * The auth header in cURL's list form, for the native concurrent path.
     *
     * @return list<string>
     */
    public function curlAuthHeaders(SurfaceAttachment $attachment): array
    {
        return $this->authMode === 'bearer'
            ? ['Authorization: '.$this->bearer($attachment)]
            : [];
    }

    /**
     * The redirect option for one request. The setting in force is the
     * caller's `allow_redirects` when it passes one (a per-request option
     * replaces the client's, as in Guzzle), otherwise the injected client's own
     * default. A client whose setting cannot be read is taken to have Guzzle's
     * default, unless this endpoint was built with `followRedirects: false`.
     *
     * Off is sent as an explicit `false`, so it stays off whatever the client's
     * defaults are; on is {@see redirectOptions()} with the hop limit asked
     * for, never more than five, and the setting's own `strict` and
     * `on_redirect`.
     *
     * @param  array<string, mixed>  $callerOptions
     * @return array{allow_redirects: false|array{max: int, strict: bool, on_redirect: Closure}}
     */
    private function redirectRule(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $callerOptions, ?float $lastStart): array
    {
        // The caller's options over the client's own, as Guzzle merges them.
        $options = $callerOptions + $this->clientOptions();
        $refused = self::followedByHandler($options, ClientInterface::MAJOR_VERSION);
        if ($refused !== null) {
            throw new HumanPlusException("The HTTP client is set to follow redirects by itself, with the option {$refused}. Remove that option and use `allow_redirects` instead. The request was not sent.");
        }
        if (! $this->followRedirects) {
            return ['allow_redirects' => false];
        }
        $setting = array_key_exists('allow_redirects', $options) ? $options['allow_redirects'] : true;
        $limit = self::redirectLimit($setting);

        if ($limit === null) {
            return ['allow_redirects' => false];
        }
        $hook = is_array($setting) ? $setting['on_redirect'] ?? null : null;

        return $this->redirectOptions($url, $limit, is_array($setting) && ! empty($setting['strict']), static function (mixed ...$arguments) use ($hook, $lastStart): void {
            if ($lastStart !== null && microtime(true) >= $lastStart) {
                throw new HumanPlusException(self::TIMED_OUT);
            }
            if (is_callable($hook)) {
                $hook(...$arguments);
            }
        });
    }

    /**
     * The injected client's own options, or none when it does not tell. A client
     * that wraps another may tell its own and not the inner one's.
     * getConfig() is not on ClientInterface in every supported major, and a
     * decorator may leave it out, refuse it or answer anything.
     *
     * @internal
     *
     * @return array<array-key, mixed>
     */
    public function clientOptions(): array
    {
        try {
            $config = self::configOf($this->http);
        } catch (Throwable) {
            $config = null;
        }

        return is_array($config) ? $config : [];
    }

    /** An `object`, not a ClientInterface: whether that interface has getConfig() depends on the installed Guzzle. */
    private static function configOf(object $client): mixed
    {
        return is_callable([$client, 'getConfig']) ? $client->getConfig() : null;
    }

    /**
     * The option that has curl or PHP's stream wrapper follow redirects by
     * itself, or null when none does. Neither the address nor the number of
     * hops could be checked then, also when `allow_redirects` is off.
     *
     * Only what the options say: one that a middleware sets later is not in
     * them. Which handler will send is not known here, so either option counts.
     * Guzzle 8 refuses both options itself.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $options  the request's options over the client's
     * @param  int  $guzzle  the installed major version
     */
    public static function followedByHandler(array $options, int $guzzle): ?string
    {
        if ($guzzle >= 8) {
            return null;
        }
        $curl = $options['curl'] ?? null;
        if (is_array($curl) && (bool) ($curl[self::CURLOPT_FOLLOWLOCATION] ?? false)) {
            return 'CURLOPT_FOLLOWLOCATION';
        }
        $context = $options['stream_context'] ?? null;
        $http = is_array($context) ? ($context['http'] ?? null) : null;

        return is_array($http) && (bool) ($http['follow_location'] ?? false) ? 'stream_context.http.follow_location' : null;
    }

    /**
     * How many hops an `allow_redirects` setting allows, or null when it
     * allows none. The same rule as in prism-mcp and prism-browser.
     *
     * `true` is the default of five; any other value that is not an array is
     * off; an empty array is off; an array without `max` takes the default. A
     * `max` counts when it is a whole number of 1 or more, written as an integer
     * or as digits, and is off otherwise, also where Guzzle 7 would follow
     * (`true`, a text, a fraction such as 2.5). The result is never above five.
     *
     * @internal
     */
    public static function redirectLimit(mixed $setting): ?int
    {
        if ($setting === true) {
            return self::MAX_REDIRECTS;
        }
        if (! is_array($setting) || $setting === []) {
            return null;
        }
        if (! array_key_exists('max', $setting)) {
            return self::MAX_REDIRECTS;
        }
        $max = $setting['max'];
        if (is_string($max) && preg_match('/^[0-9]+\z/', $max) === 1) {
            $max = (int) $max;
        }
        if (! is_int($max) || $max < 1) {
            return null;
        }

        return min($max, self::MAX_REDIRECTS);
    }

    /**
     * Redirects are followed only while the scheme, host and effective port
     * stay those of the URL that was checked. Anything else is refused before
     * the next request is sent, so it never reaches the other server and the
     * relay policy above is never bypassed by a redirect. Passed per request so
     * it holds whatever client was injected.
     *
     * Every hop is compared with the checked URL rather than the previous hop,
     * which is the same answer when each hop must match. `$hook` is the
     * application's own `on_redirect`; it is called only for a hop that is
     * about to be followed.
     *
     * @return array{allow_redirects: array{max: int, strict: bool, on_redirect: Closure}}
     */
    public function redirectOptions(string $url, int $max = self::MAX_REDIRECTS, bool $strict = false, ?callable $hook = null): array
    {
        $origin = self::origin($url);

        return ['allow_redirects' => [
            'max' => max(1, min($max, self::MAX_REDIRECTS)),
            'strict' => $strict,
            'on_redirect' => static function (mixed $request, mixed $response, Stringable $next) use ($origin, $hook): void {
                if ($origin === null || self::origin((string) $next) !== $origin) {
                    throw new HumanPlusException('Fancy relay redirected to a different origin; the redirect was not followed.');
                }
                if ($hook !== null) {
                    $hook($request, $response, $next);
                }
            },
        ]];
    }

    /**
     * `scheme://host:port`, with the port made explicit, or null when one of the
     * three is not known.
     */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };

        return $port === null ? null : $scheme.'://'.strtolower($parts['host']).':'.$port;
    }

    /** @return array{}|array{proxy: string} */
    public function networkOptions(): array
    {
        return $this->egressProxy === null ? [] : ['proxy' => $this->egressProxy];
    }

    public function proxy(): ?string
    {
        return $this->egressProxy;
    }

    public function timeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }

    /**
     * Distinguish "the surface is gone" from "you are not allowed" from "your
     * revision is stale" from "something else broke", because a caller does
     * something different with each and a generic failure makes all four look
     * like a retry — and a blind retry is exactly what turns a stale revision
     * into a lost update.
     */
    public function assertLive(ResponseInterface $response, bool $detach = false): void
    {
        $this->assertStatus($response->getStatusCode(), $detach);
    }

    /** The HTTP status determines the category; untrusted body text cannot change it. */
    public function assertStatus(int $status, bool $detach = false): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }
        if ($status === 410) {
            if ($detach) {
                return;
            }
            throw new SurfaceUnavailable('The Fancy surface is gone; this attachment cannot resume.');
        }
        if ($status === 401) {
            throw new AttachmentUnauthorized('The Fancy surface attachment is unauthorized.');
        }
        if ($status === 409) {
            throw new SurfaceRevisionRejected('The Fancy relay rejected the revision this call was pinned to.');
        }
        throw new HumanPlusException(sprintf('Fancy relay failed with HTTP %d.', $status));
    }

    /** @param array<string, mixed> $frame */
    public static function encode(array $frame): string
    {
        return json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * A declared host is not the same as a safe one.
     *
     * The allow-list says who we are willing to talk to; this says where that
     * name currently points. Both are needed, and neither is a rebinding
     * boundary on its own — the resolution here and the connection later are
     * two separate lookups, which is what the egress proxy is actually for.
     */
    private function assertPublicHost(string $host): void
    {
        $bare = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            if (RelayAddressPolicy::isNonPublicAddress($bare)) {
                throw new AttachmentUnauthorized('Human+ relay resolved to a private or reserved address.');
            }

            return;
        }
        if ($this->allowUnverifiedEgress) {
            return;
        }
        $records = @dns_get_record($bare, DNS_A | DNS_AAAA);
        if ($records === false || $records === []) {
            throw new AttachmentUnauthorized('Human+ relay host did not resolve to a public address.');
        }
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (! is_string($address) || RelayAddressPolicy::isNonPublicAddress($address)) {
                throw new AttachmentUnauthorized('Human+ relay resolved to a private or reserved address.');
            }
        }
    }
}
