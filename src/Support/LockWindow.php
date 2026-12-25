<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Support;

use Closure;

/**
 * Until when this process holds the lock on an attachment. The store writes it
 * and the relay endpoint reads it, so that a worker whose lock has ended sends
 * nothing more: another worker can be at the same attachment by then. When locks
 * on one attachment are nested, the earlier end counts.
 *
 * @internal
 */
final class LockWindow
{
    /** Cache stores count whole seconds, and the lock began before their answer was here. */
    private const MARGIN_SECONDS = 2;

    /** @var array<string, float> */
    private static array $ends = [];

    /**
     * The configured span of each held lock, kept beside its end so the relay
     * endpoint can refuse a request timeout the lock was never long enough to
     * hold. Restored with the end when a nested lock is released; the shorter
     * span counts while two are held, as the earlier end does.
     *
     * @var array<string, int>
     */
    private static array $spans = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $callback  starts when the lock has just been taken
     * @return T
     */
    public static function during(string $id, int $seconds, Closure $callback): mixed
    {
        $outerEnd = self::endOf($id);
        $outerSpan = self::$spans[$id] ?? null;
        self::$ends[$id] = min($outerEnd ?? INF, microtime(true) + $seconds - self::MARGIN_SECONDS);
        self::$spans[$id] = min($outerSpan ?? PHP_INT_MAX, $seconds);
        try {
            return $callback();
        } finally {
            if ($outerEnd === null) {
                unset(self::$ends[$id]);
            } else {
                self::$ends[$id] = $outerEnd;
            }
            if ($outerSpan === null) {
                unset(self::$spans[$id]);
            } else {
                self::$spans[$id] = $outerSpan;
            }
        }
    }

    /** Null when nobody told: a store of the application's own, or none that locks. */
    public static function endOf(string $id): ?float
    {
        return self::$ends[$id] ?? null;
    }

    public static function hasEnded(string $id): bool
    {
        return microtime(true) >= (self::endOf($id) ?? INF);
    }

    /**
     * Whether the active lock on $id — if any — was configured long enough to
     * hold a single request of $timeoutSeconds, allowing for the window's own
     * margin. True when nothing locks the id, since then no lock makes a
     * promise a request could outlast.
     */
    public static function holds(string $id, int $timeoutSeconds): bool
    {
        $span = self::$spans[$id] ?? null;

        return $span === null || $span - self::MARGIN_SECONDS >= $timeoutSeconds;
    }
}
