<?php

declare(strict_types=1);

namespace Tests\Support {
    /** Lets the relay code see a later time, without waiting for it. */
    final class Clock
    {
        public static float $ahead = 0.0;

        /** One second passes right after the first look at the clock from this time on. */
        public static ?float $pauseAt = null;

        public static function now(bool $asFloat): string|float
        {
            if (! $asFloat) {
                return \microtime();
            }
            $now = \microtime(true) + self::$ahead;
            if (self::$pauseAt !== null && self::$ahead >= self::$pauseAt) {
                self::$pauseAt = null;
                self::$ahead++;
            }

            return $now;
        }
    }
}

namespace Prism\HumanPlus\Support {
    use Tests\Support\Clock;

    function microtime(bool $asFloat = false): string|float
    {
        return Clock::now($asFloat);
    }
}

namespace Prism\HumanPlus\Transport {
    use Tests\Support\Clock;

    function microtime(bool $asFloat = false): string|float
    {
        return Clock::now($asFloat);
    }
}
