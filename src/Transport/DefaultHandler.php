<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Transport;

use Closure;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;
use LogicException;
use ReflectionFunction;
use ReflectionObject;
use Throwable;

/**
 * Tells whether a handler is the one Guzzle builds by itself, with nothing set
 * on it. In any doubt the answer is no: a mock, an application's own handler
 * or a default handler with own settings must never be passed over.
 *
 * It is compared with a sample made from Guzzle's public constructors, not
 * with `Utils::chooseHandler()`, which gives whatever an application has set
 * there. Everything is only read.
 *
 * @internal
 */
final class DefaultHandler
{
    /** What a handler changes while it is used. Every other property has to hold what a new one holds. */
    private const CHANGES_WITH_USE = [
        '_mh', 'active', 'activeProxyTunnelHandles', 'activeProxyTunnelSignatures', 'closing', 'deferredAdds', 'deferredCancels',
        'deferredClose', 'deferredCloseExplicit', 'delays', 'executingMulti', 'finishingDeferredWork', 'handles', 'lastHeaders',
        'messageProcessingDepth', 'multiExecDepth', 'multiHandle', 'onStatsException', 'poolMayHoldTunnels', 'proxyTunnelOwner', 'sessionCache',
    ];

    public static function is(mixed $handler): bool
    {
        try {
            $stream = new StreamHandler;
            $curl = self::layer('wrapTlsFallback', Proxy::wrapSync(new CurlMultiHandler, new CurlHandler), $stream);

            return self::same($handler, Proxy::wrapStreaming($curl, $stream));
        } catch (Throwable) {
            return false;
        }
    }

    /** Only some versions of Guzzle 7 have this layer. */
    private static function layer(string $name, callable $handler, callable $stream): callable
    {
        return method_exists(Proxy::class, $name) ? Proxy::$name($handler, $stream) : $handler;
    }

    private static function same(mixed $one, mixed $sample, int $depth = 0): bool
    {
        if ($depth > 20) {
            return false;
        }
        if (is_array($one) && is_array($sample)) {
            foreach ($one as $key => $value) {
                if (! array_key_exists($key, $sample) || ! self::same($value, $sample[$key], $depth + 1)) {
                    return false;
                }
            }

            return count($one) === count($sample);
        }
        if (! is_object($one) || ! is_object($sample)) {
            return $one === $sample;
        }
        if ($one::class !== $sample::class) {
            return false;
        }

        return $one instanceof Closure && $sample instanceof Closure
            ? self::same(self::closure($one), self::closure($sample), $depth + 1)
            : self::same(self::settings($one), self::settings($sample), $depth + 1);
    }

    /** @return array<string, mixed> */
    private static function closure(Closure $closure): array
    {
        $read = new ReflectionFunction($closure);

        return ['file' => $read->getFileName(), 'line' => $read->getStartLine(), 'uses' => $read->getClosureUsedVariables()];
    }

    /** @return array<string, mixed> */
    private static function settings(object $handler): array
    {
        $read = new ReflectionObject($handler);
        if ($read->getParentClass() !== false) {
            throw new LogicException('Private settings of a parent class would not be seen.');
        }
        $settings = [];
        foreach ($read->getProperties() as $property) {
            if (! $property->isStatic() && ! in_array($property->getName(), self::CHANGES_WITH_USE, true)) {
                $settings[$property->getName()] = $property->isInitialized($handler) ? $property->getValue($handler) : 'not set';
            }
        }

        return $settings;
    }
}
