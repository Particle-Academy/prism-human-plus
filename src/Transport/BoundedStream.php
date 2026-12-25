<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Transport;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * The body of a streamed response, with an end for all of it: connecting, the
 * headers and the body.
 *
 * Guzzle sends a streamed request with PHP's own HTTP reader, which has no
 * limit for the headers as a whole. This sends it with Guzzle's curl handler
 * instead, one step at a time, and looks at the clock between the steps. Only
 * for a client with Guzzle's own default handler; {@see clientFor()} gives
 * null for every other one, and that client then sends as it always did.
 *
 * The response is given on at its final headers. When the time is over after
 * that, the body just ends: a middleware that repeats failed requests must not
 * see an error for a request that was answered.
 *
 * @internal
 */
final class BoundedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    /** What may wait to be read. One step gives far less, unless a small answer unpacks to a very large one. */
    private const MOST_WAITING = 16777216;

    /** Guzzle's own: with one of these in the `curl` option the answer would not arrive here. */
    private const CURL_OUTPUT = [CURLOPT_FILE, CURLOPT_HEADERFUNCTION, CURLOPT_RETURNTRANSFER, CURLOPT_WRITEFUNCTION, CURLOPT_WRITEHEADER];

    private readonly StreamInterface $stream;

    private ?CurlMultiHandler $curl = null;

    private ?PromiseInterface $transfer = null;

    /**
     * Everything that was waiting when this was last used up. `read()` gives it
     * out from here, because Guzzle's buffer copies all the rest on every read.
     * Nothing more is received while some of it is left.
     */
    private string $part = '';

    /** How much of it has been given out. */
    private int $given = 0;

    private function __construct(private readonly float $deadline)
    {
        $this->stream = new BufferStream(self::MOST_WAITING);
    }

    /** A copy of the client that sends streamed requests with this limit, or null when that cannot be done safely. */
    public static function clientFor(ClientInterface $http, float $deadline): ?ClientInterface
    {
        try {
            $version = curl_version();
            $config = $http instanceof Client && $http::class === Client::class ? $http->getConfig() : null;
            $stack = is_array($config) ? $config['handler'] ?? null : null;
            if (! $stack instanceof HandlerStack || $stack::class !== HandlerStack::class
                || ! is_array($version) || $version['version_number'] < 0x073600 || ($version['features'] & CURL_VERSION_SSL) === 0) {
                return null;
            }
            $stack = clone $stack;
            $default = false;
            // Pushed last, so it stands next to the handler, and what it gets is the handler itself.
            $stack->push(static function (callable $handler) use ($deadline, &$default): Closure {
                $default = DefaultHandler::is($handler);

                return static fn (RequestInterface $request, #[\SensitiveParameter] array $options): PromiseInterface => empty($options['stream']) || ! empty($options['stream_context']) || array_intersect(self::CURL_OUTPUT, array_keys((array) ($options['curl'] ?? []))) !== []
                    ? $handler($request, $options)
                    : (new self($deadline))->send($request, $options);
            });
            $stack->resolve();

            return $default ? new Client(['handler' => $stack] + $config) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $options */
    private function send(RequestInterface $request, #[\SensitiveParameter] array $options): PromiseInterface
    {
        $answer = null;
        $began = microtime(true);
        $onStats = $options['on_stats'] ?? null;
        $onHeaders = $options['on_headers'] ?? null;
        $wait = (float) ($options['delay'] ?? 0) / 1000;
        unset($options['delay'], $options['on_stats'], $options['read_timeout'], $options['stream']);
        $options['sink'] = $this->stream;
        // Static: this object must not hold itself, or a response that a middleware drops would stay open.
        $options['on_headers'] = static function (ResponseInterface $response, mixed ...$more) use (&$answer, $onHeaders): void {
            if ($answer === null && $response->getStatusCode() >= 200) {
                if (is_callable($onHeaders)) {
                    $onHeaders($response, ...$more);
                }
                $answer = $response;
            }
        };
        try {
            if ($wait > 0) {
                usleep((int) (1000000 * max(0, min($wait, $this->deadline - $began))));
            }
            $left = $this->deadline - microtime(true);
            // Also for each redirect and each repeat: once the time is over, nothing more is sent.
            if ($left >= 0.01) {
                $limit = $options['timeout'] ?? 0;
                $options['timeout'] = is_numeric($limit) && (float) $limit > 0 ? min((float) $limit, $left) : $left;
                $this->start($request, $options, ClientInterface::MAJOR_VERSION);
            }
            while ($answer === null && $this->step());
            $error = $answer !== null ? null
                : ($this->transfer === null ? null : Utils::inspect($this->transfer)['reason'] ?? null) ?? new ConnectException('No final response headers arrived in time.', $request);
            // The redirect middleware does not close the answer it follows.
            if ($answer === null || ($answer->getStatusCode() >= 300 && $answer->getStatusCode() < 400)) {
                $this->close();
            }
            // Not back into $answer, which the transfer holds: this object would hold itself then.
            $response = $answer?->withBody($this);
            if (is_callable($onStats)) {
                $onStats(new TransferStats($request, $response, microtime(true) - $began, $error, []));
            }

            return $response === null ? Create::rejectionFor($error) : Create::promiseFor($response);
        } catch (Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    /**
     * On Guzzle 7 the answer of a proxy to CONNECT has to be hidden, or its 200
     * would count as the relay's. Guzzle 8 hides it itself. Guzzle 7 announces
     * for that option that Guzzle 8 will refuse it. A deprecation that names the
     * option is kept back here, whatever else it says; every other notice goes to
     * the application's error handler.
     * PHP does not tell for which levels that one was set, so during this step
     * it can be called for a level it was not set for.
     *
     * @param  array<string, mixed>  $options
     */
    private function start(RequestInterface $request, #[\SensitiveParameter] array $options, int $guzzle): void
    {
        $this->curl = new CurlMultiHandler(['select_timeout' => 0.1]);
        if ($guzzle >= 8) {
            $this->transfer = ($this->curl)($request, $options);

            return;
        }
        $options['curl'] = [CURLOPT_SUPPRESS_CONNECT_HEADERS => true] + ($options['curl'] ?? []);
        $previous = null;
        $previous = set_error_handler(static function (int $type, string $message, mixed ...$more) use (&$previous): bool {
            if ($type === E_USER_DEPRECATED && str_contains($message, 'CURLOPT_SUPPRESS_CONNECT_HEADERS')) {
                return true;
            }

            return is_callable($previous) && $previous($type, $message, ...$more) !== false;
        });
        try {
            $this->transfer = ($this->curl)($request, $options);
        } finally {
            restore_error_handler();
        }
    }

    /** One step of at most about 0.1 seconds. False when there is nothing more to come. */
    private function step(): bool
    {
        if ($this->pending() && microtime(true) >= $this->deadline) {
            $this->close();
        }
        if ($this->pending()) {
            $this->curl?->tick();
        }

        return $this->pending();
    }

    private function pending(): bool
    {
        return $this->transfer?->getState() === PromiseInterface::PENDING;
    }

    public function eof(): bool
    {
        return $this->part === '' && $this->stream->eof() && ! $this->pending();
    }

    /** Waits for the next bytes, and gives none once the time is over or the other side has ended. */
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new RuntimeException('The length of a read cannot be negative.');
        }
        while ($this->part === '' && $this->stream->getSize() === 0 && $this->step());
        if ($this->part === '') {
            $this->part = $this->stream->getContents();
            $this->given = 0;
        }
        $bytes = substr($this->part, $this->given, $length);
        $this->given += strlen($bytes);
        if ($this->given === strlen($this->part)) {
            $this->part = '';
        }

        return $bytes;
    }

    public function detach()
    {
        $this->part = '';

        return $this->stream->detach();
    }

    public function getSize(): ?int
    {
        return null;
    }

    /** Closes the body of a response when it is one of these. Any other body belongs to the application's client. */
    public static function end(ResponseInterface $response): void
    {
        $body = $response->getBody();
        if ($body instanceof self) {
            $body->close();
        }
    }

    /** Ends the connection at once, whether or not the answer was complete. What has arrived can still be read. */
    public function close(): void
    {
        $transfer = $this->transfer;
        $this->transfer = null;
        $transfer?->cancel();
        $this->curl = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
