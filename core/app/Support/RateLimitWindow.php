<?php

namespace App\Support;

use Illuminate\Cache\RateLimiter;

/**
 * A rate-limit window that ends further ahead than its own length was opened
 * under another clock: the cache keeps an absolute expiry, so a counter written
 * while the clock ran days ahead outlives the window by those days once the
 * clock is set back, and every call it counts stays refused until then.
 */
class RateLimitWindow
{
    /** Forgets the counter of `$key` when its window cannot have been opened under this clock. */
    public static function forgetIfFromAnotherClock(RateLimiter $limiter, string $key, int $decaySeconds): void
    {
        if ($limiter->availableIn($key) > $decaySeconds) {
            $limiter->clear($key);
        }
    }
}
