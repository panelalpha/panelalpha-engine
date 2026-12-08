<?php

namespace App\Http\Middleware;

use App\Support\RateLimitWindow;
use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests as LaravelThrottleRequests;

/**
 * Laravel's throttle, except that a window opened under another clock is
 * dropped before it is counted (see {@see RateLimitWindow}). Without this a
 * clock set back after running ahead kept every call from the panel at 429
 * until the clock caught up again, days later.
 */
class ThrottleRequests extends LaravelThrottleRequests
{
    protected function handleRequest($request, Closure $next, array $limits)
    {
        foreach ($limits as $limit) {
            RateLimitWindow::forgetIfFromAnotherClock($this->limiter, $limit->key, (int) $limit->decaySeconds);
        }

        return parent::handleRequest($request, $next, $limits);
    }
}
