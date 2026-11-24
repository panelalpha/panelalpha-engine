<?php

namespace App\Mcp;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The MCP endpoint's budget per token. A refusal is a JSON-RPC error a client can
 * act on, not the framework's bare message, which reads to a client as a broken transport.
 */
final class McpRateLimit
{
    public const PER_MINUTE = 60;

    /** JSON-RPC's range for errors a server defines. */
    public const ERROR_CODE = -32000;

    public static function for(Request $request): Limit
    {
        return Limit::perMinute(self::PER_MINUTE)
            ->by(optional($request->user()?->currentAccessToken())->id ?: $request->ip())
            ->response(static fn (Request $request, array $headers): JsonResponse => self::refusal($request, $headers));
    }

    /** @param  array<string, mixed>  $headers */
    public static function refusal(Request $request, array $headers): JsonResponse
    {
        $retryAfter = (int) ($headers['Retry-After'] ?? 60);

        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => self::requestId($request),
            'error' => [
                'code' => self::ERROR_CODE,
                'message' => sprintf('Rate limited: %d requests a minute per token. Retry after %d seconds.', self::PER_MINUTE, $retryAfter),
                'data' => ['retry_after' => $retryAfter, 'limit_per_minute' => self::PER_MINUTE],
            ],
        ], 429, $headers);
    }

    private static function requestId(Request $request): string|int|null
    {
        $id = json_decode($request->getContent(), true)['id'] ?? null;

        return is_string($id) || is_int($id) ? $id : null;
    }
}
