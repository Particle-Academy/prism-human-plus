<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Transport;

use GuzzleHttp\ClientInterface;
use Prism\HumanPlus\Contracts\RelayTransport;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Support\LockWindow;
use RuntimeException;

/**
 * Fancy's client-scoped SSE + POST relay transport.
 *
 * The broker queues a correlated response for its client id, which lets the
 * PHP transport POST before opening its bounded receive stream. This ordering
 * works with synchronous queue workers and avoids parking one HTTP handler
 * while another request is still needed to produce the first event.
 *
 * **This is the transport to reach for first.** One round trip, no polling
 * interval, and the response arrives the instant the broker has it. Reach for
 * {@see LongPollRelayTransport} only when the streaming leg cannot survive the
 * trip - a runtime with no streaming client, a proxy that buffers the response,
 * a gateway that kills a request producing no bytes. That is a different
 * problem from throughput, and neither transport solves throughput.
 *
 * Every check between the invitation and the wire lives in
 * {@see RelayEndpoint}, which both transports compose. This class owns exactly
 * one thing the other does not: how it waits.
 */
final readonly class SsePostRelayTransport implements RelayTransport
{
    private const TIMED_OUT = 'Fancy relay timed out before the correlated response arrived.';

    private RelayEndpoint $endpoint;

    /**
     * @param  list<string>  $allowedRelayHosts
     * @param  list<int>  $allowedRelayPorts
     * @param  bool  $followRedirects  False turns relay redirects off; see {@see RelayEndpoint}.
     */
    public function __construct(
        ClientInterface $http,
        array $allowedRelayHosts,
        private int $timeoutSeconds = 30,
        private int $maxFrameBytes = 262144,
        array $allowedRelayPorts = [443],
        ?string $egressProxy = null,
        bool $allowUnverifiedEgress = false,
        string $authMode = 'query',
        private bool $useNativeCurl = false,
        bool $followRedirects = true,
    ) {
        $this->endpoint = new RelayEndpoint(
            $http,
            $allowedRelayHosts,
            $timeoutSeconds,
            $allowedRelayPorts,
            $egressProxy,
            $allowUnverifiedEgress,
            $authMode,
            $followRedirects,
            $maxFrameBytes,
        );
    }

    public function exchange(SurfaceAttachment $attachment, array $frame): array
    {
        $startedAt = microtime(true);
        if ($this->useNativeCurl) {
            $until = min($startedAt + $this->timeoutSeconds, LockWindow::endOf($attachment->id) ?? INF);

            return $this->exchangeNative($attachment, $frame, $this->endpoint->base($attachment), $until);
        }
        $deadline = $this->timeoutSeconds > 0 ? $startedAt + $this->timeoutSeconds : null;
        $this->endpoint->post($attachment, 'inbox', $frame);
        $streamResponse = $this->endpoint->get($attachment, 'events', ['direction' => 'outbound'], [
            'stream' => true,
            // Never 0, which would mean no limit.
            'timeout' => $deadline === null ? $this->timeoutSeconds : max(0.001, $deadline - microtime(true)),
            'headers' => $this->endpoint->headers($attachment, ['Accept' => 'text/event-stream', 'Cache-Control' => 'no-cache']),
        ]);

        $expectedId = $frame['id'] ?? null;
        $buffer = '';
        $body = $streamResponse->getBody();
        try {
            while (! $body->eof()) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    throw new HumanPlusException(self::TIMED_OUT);
                }
                try {
                    $buffer .= $body->read(8192);
                } catch (RuntimeException $e) {
                    throw $deadline !== null && microtime(true) >= $deadline ? new HumanPlusException(self::TIMED_OUT) : $e;
                }
                if (strlen($buffer) > $this->maxFrameBytes) {
                    throw new HumanPlusException('Fancy relay response exceeded the frame byte budget.');
                }
                while (($boundary = strpos($buffer, "\n\n")) !== false) {
                    $event = substr($buffer, 0, $boundary);
                    $buffer = substr($buffer, $boundary + 2);
                    $data = $this->eventData($event);
                    if ($data === null) {
                        continue;
                    }
                    $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded) && ($decoded['id'] ?? null) === $expectedId) {
                        return $decoded;
                    }
                }
            }
            throw new HumanPlusException($deadline !== null && microtime(true) >= $deadline
                ? self::TIMED_OUT
                : 'Fancy relay stream ended before the correlated response arrived.');
        } finally {
            BoundedStream::end($streamResponse);
        }
    }

    /**
     * @param  array<string, mixed>  $frame
     * @return array<string, mixed>
     */
    private function exchangeNative(SurfaceAttachment $attachment, array $frame, string $base, float $deadline): array
    {
        if (! function_exists('curl_multi_init')) {
            throw new HumanPlusException('Native concurrent Human+ transport requires ext-curl.');
        }
        if (($this->timeoutSeconds > 0 && microtime(true) >= $deadline) || LockWindow::hasEnded($attachment->id)) {
            throw new HumanPlusException(self::TIMED_OUT);
        }
        $expectedId = $frame['id'] ?? null;
        $decoded = null;
        $buffer = '';
        $get = curl_init($base.'/events?'.$this->endpoint->query($attachment, ['direction' => 'outbound']));
        $post = curl_init($base.'/inbox?'.$this->endpoint->query($attachment));
        // Redirects are not followed on this path at all (also cURL's default).
        $common = [CURLOPT_TIMEOUT => $this->timeoutSeconds, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $this->curlHeaders($attachment)];
        $proxy = $this->endpoint->proxy();
        if ($proxy !== null) {
            $common[CURLOPT_PROXY] = $proxy;
            // Nothing is exempt. Without it curl takes exemptions from NO_PROXY in the environment.
            $common[CURLOPT_NOPROXY] = '';
        }
        curl_setopt_array($get, $common + [
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$buffer, &$decoded, $expectedId): int {
                $buffer .= $chunk;
                if (strlen($buffer) > $this->maxFrameBytes) {
                    return 0;
                }
                while (($boundary = strpos($buffer, "\n\n")) !== false) {
                    $event = substr($buffer, 0, $boundary);
                    $buffer = substr($buffer, $boundary + 2);
                    $data = $this->eventData($event);
                    if ($data === null) {
                        continue;
                    }
                    $candidate = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($candidate) && ($candidate['id'] ?? null) === $expectedId) {
                        $decoded = $candidate;

                        return 0;
                    }
                }

                return strlen($chunk);
            },
        ]);
        // The answer to the POST is not used, so it is only counted.
        $answered = 0;
        curl_setopt_array($post, $common + [
            CURLOPT_POST => true,
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$answered): int {
                $answered += strlen($chunk);

                return $answered > $this->maxFrameBytes ? 0 : strlen($chunk);
            },
            CURLOPT_HTTPHEADER => [...$this->curlHeaders($attachment), 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => RelayEndpoint::encode($frame),
        ]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $get);
        $postAdded = false;
        $running = null;
        $getDone = false;
        $postDone = false;
        $postResult = CURLE_OK;
        try {
            do {
                if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                    throw new HumanPlusException('Fancy relay transport failed.');
                }
                // The relay's own final status: 0 while there is none, also after a proxy's answer to CONNECT.
                if (! $postAdded && curl_getinfo($get, CURLINFO_RESPONSE_CODE) >= 200) {
                    // Native mode opens GET first. Recheck the name before the second HTTP leg.
                    $this->endpoint->base($attachment);
                    if (microtime(true) >= $deadline) {
                        throw new HumanPlusException(self::TIMED_OUT);
                    }
                    curl_multi_add_handle($multi, $post);
                    $postAdded = true;
                }
                while (($completed = curl_multi_info_read($multi)) !== false) {
                    if ($completed['handle'] === $post) {
                        $postDone = true;
                        $postResult = $completed['result'];
                    } elseif ($completed['handle'] === $get) {
                        $getDone = true;
                    }
                }
                if ($postDone) {
                    // A correlated GET frame is not acceptance of the POST that caused it.
                    $this->endpoint->assertStatus((int) curl_getinfo($post, CURLINFO_RESPONSE_CODE));
                    if ($answered > $this->maxFrameBytes) {
                        throw new HumanPlusException(AnswerBuffer::TOO_LARGE);
                    }
                    if ($postResult !== CURLE_OK) {
                        throw new HumanPlusException('Fancy relay POST transport failed.');
                    }
                    $getStatus = (int) curl_getinfo($get, CURLINFO_RESPONSE_CODE);
                    if ($getStatus !== 0) {
                        $this->endpoint->assertStatus($getStatus);
                    }
                    if ($decoded !== null && $getStatus >= 200 && $getStatus < 300) {
                        return $decoded;
                    }
                    if ($getDone) {
                        throw new HumanPlusException('Fancy relay stream ended before the correlated response arrived.');
                    }
                } elseif ($getDone && ! $postAdded) {
                    throw new HumanPlusException('Fancy relay GET transport failed.');
                }
                if (microtime(true) >= $deadline) {
                    throw new HumanPlusException(self::TIMED_OUT);
                }
                curl_multi_select($multi, 0.1);
            } while ($running > 0 || ! $postDone);
        } finally {
            curl_multi_remove_handle($multi, $get);
            if ($postAdded) {
                curl_multi_remove_handle($multi, $post);
            }
            curl_close($get);
            curl_close($post);
            curl_multi_close($multi);
        }
        throw new HumanPlusException('Fancy relay stream ended before the correlated response arrived.');
    }

    /** @return list<string> */
    private function curlHeaders(SurfaceAttachment $attachment): array
    {
        return ['Accept: text/event-stream', 'Cache-Control: no-cache', ...$this->endpoint->curlAuthHeaders($attachment)];
    }

    public function notify(SurfaceAttachment $attachment, array $frame): void
    {
        $this->endpoint->post($attachment, 'inbox', $frame);
    }

    public function detach(SurfaceAttachment $attachment): void
    {
        $this->endpoint->post($attachment, 'unregister', detach: true);
    }

    private function eventData(string $event): ?string
    {
        $lines = preg_split('/\r?\n/', $event) ?: [];
        $data = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, 'data:')) {
                $data[] = ltrim(substr($line, 5));
            }
        }

        return $data === [] ? null : implode("\n", $data);
    }
}
