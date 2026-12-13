<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * At most $limit requests run a route at once, across every PHP-FPM worker;
 * one more is answered 429 straight away. For a route that keeps its worker
 * waiting on something outside the engine, so it cannot take the whole pool
 * the REST API and MCP share. A slot a dead worker held frees itself after
 * $holdSeconds. A per-project limit counts each project's requests apart.
 */
class LimitConcurrentRequests
{
    /** What a refused caller is told to wait: a slot is freed as soon as one of the running requests ends. */
    public const RETRY_AFTER_SECONDS = 5;

    /** The route middleware string for this limit. */
    public static function using(string $name, int $limit, int $holdSeconds): string
    {
        return self::class.':'.$name.','.$limit.','.$holdSeconds;
    }

    /** The route middleware string for a limit each project of the route's `{username}` has to itself. */
    public static function perProject(string $name, int $limit, int $holdSeconds): string
    {
        return self::using($name, $limit, $holdSeconds).',username';
    }

    public function handle(Request $request, Closure $next, string $name, string $limit, string $holdSeconds, string $perParameter = ''): Response
    {
        $key = 'concurrent-requests:'.$name;
        $running = "{$limit} of these requests are already running.";
        if ($perParameter !== '') {
            $scope = strtolower((string) $request->route($perParameter));
            $key .= ':'.$scope.':';
            $running = "{$limit} of these requests are already running on '{$scope}'.";
        }

        return Cache::funnel($key)
            ->limit((int) $limit)
            ->releaseAfter((int) $holdSeconds)
            ->block(0)
            ->then(
                static fn (): Response => $next($request),
                static fn (): never => throw new ThrottleRequestsException(
                    $running.' Try again in a moment.',
                    null,
                    ['Retry-After' => (string) self::RETRY_AFTER_SECONDS],
                ),
            );
    }
}
