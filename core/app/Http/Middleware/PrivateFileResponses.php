<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** A file the API serves is one caller's data: Symfony marks a file response public, which lets a shared cache keep it. */
class PrivateFileResponses
{
    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);
        if ($response instanceof BinaryFileResponse) {
            self::keepPrivate($response);
        }

        return $response;
    }

    private static function keepPrivate(Response $response): void
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
    }
}
