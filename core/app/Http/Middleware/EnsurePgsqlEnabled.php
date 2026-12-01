<?php

namespace App\Http\Middleware;

use App\Exceptions\ProblemException;
use App\Support\PgsqlFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses every PostgreSQL endpoint, with a 409 saying why, on an engine whose
 * operator has not turned PostgreSQL on ({@see PgsqlFeature}).
 */
class EnsurePgsqlEnabled
{
    public const CODE = 'pgsql_not_enabled';

    public const MESSAGE = 'PostgreSQL is not enabled on this engine. An operator can turn it on on the server.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! app(PgsqlFeature::class)->enabled()) {
            throw ProblemException::conflict('pgsql', self::CODE, self::MESSAGE);
        }

        return $next($request);
    }
}
