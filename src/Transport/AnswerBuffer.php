<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Transport;

use Closure;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Takes the body of one answer while the HTTP client reads and unpacks it, up to a limit.
 *
 * It is the `sink` of the request, see options(). Beyond the limit it takes nothing more, which has Guzzle's curl
 * handler and its stream handler stop reading. The body of a redirect or of an error is not kept.
 *
 * @internal
 */
final class AnswerBuffer implements StreamInterface
{
    use StreamDecoratorTrait;

    public const TOO_LARGE = 'Fancy relay response exceeded the frame byte budget.';

    private bool $keeps = true;

    private bool $tooLarge = false;

    private int $size = 0;

    private StreamInterface $stream;

    public function __construct(private readonly int $maxBytes)
    {
        $this->stream = Utils::streamFor('');
    }

    /**
     * The options that have a request write into this buffer. The client's own `on_headers` is still called.
     * With `stream` on, the answer would not come here, and the request would end before its time limit covers the body.
     *
     * @param  array<array-key, mixed>  $client  the client's own options
     * @return array{stream: false, sink: self, on_headers: Closure}
     */
    public function options(#[\SensitiveParameter] array $client): array
    {
        $own = $client['on_headers'] ?? null;

        return ['stream' => false, 'sink' => $this, 'on_headers' => function (mixed $response, mixed ...$more) use ($own): void {
            // Guzzle's MockHandler also calls this with an exception.
            if ($response instanceof ResponseInterface) {
                $this->begin($response);
            }
            if (is_callable($own)) {
                $own($response, ...$more);
            }
        }];
    }

    /**
     * Send the request, and refuse an answer over the limit. A handler that is stopped by the limit reports a failed
     * request, or an answer that is cut off.
     *
     * @param  Closure(): ResponseInterface  $request
     */
    public function during(Closure $request): ResponseInterface
    {
        try {
            $response = $request();
        } catch (HumanPlusException $e) {
            throw $this->tooLarge ? new HumanPlusException(self::TOO_LARGE) : $e;
        }

        return $this->tooLarge ? throw new HumanPlusException(self::TOO_LARGE) : $response;
    }

    /** The headers of an answer are here. After a redirect there is more than one answer, and only the last counts. */
    private function begin(ResponseInterface $response): void
    {
        $this->keeps = intdiv($response->getStatusCode(), 100) === 2;
        $this->tooLarge = false;
        $this->size = 0;
        $this->stream = Utils::streamFor('');
    }

    /** @param string $string */
    public function write($string): int
    {
        if (! $this->keeps) {
            return strlen($string);
        }
        if ($this->tooLarge || $this->size + strlen($string) > $this->maxBytes) {
            $this->tooLarge = true;

            return 0;
        }
        $this->size += strlen($string);

        return $this->stream->write($string);
    }
}
