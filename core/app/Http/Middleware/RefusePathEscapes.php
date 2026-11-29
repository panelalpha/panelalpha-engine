<?php

namespace App\Http\Middleware;

use App\Http\Responses\Refusal;
use Closure;
use Illuminate\Http\Request;

/**
 * Answers 400 for a path that could end somewhere other than where it names:
 * a `.` or `..` segment, or an encoded dot, slash or backslash. Checked on the
 * path as the client sent it, before routing, so whatever sits in front of the
 * engine and however it rewrites a path, a request that names one project
 * never reaches another.
 */
class RefusePathEscapes
{
    private const CODE = 'path_escapes';

    private const MESSAGE = 'A path segment may not be . or .., and a path may not carry an encoded dot, slash or backslash.';

    public function handle(Request $request, Closure $next): mixed
    {
        if (self::escapes($request->getRequestUri())) {
            return Refusal::json(400, 'path', self::CODE, self::MESSAGE, null);
        }

        return $next($request);
    }

    public static function escapes(string $requestUri): bool
    {
        $path = explode('?', $requestUri, 2)[0];

        if (preg_match('~%(2e|2f|5c)|\\\\~i', $path) === 1) {
            return true;
        }

        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }
}
