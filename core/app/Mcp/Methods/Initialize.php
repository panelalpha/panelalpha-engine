<?php

namespace App\Mcp\Methods;

use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * The package's initialize, also answering 2024-11-05: the version the engine's first MCP server gave every
 * client, which laravel/mcp 1.x no longer negotiates.
 */
final class Initialize implements Method
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $supported = self::versions();
        $requested = $request->params['protocolVersion'] ?? null;

        return JsonRpcResponse::result($request->id, [
            'protocolVersion' => in_array($requested, $supported, true) ? $requested : $supported[0],
            'capabilities' => $context->serverCapabilities ?: (object) [],
            'serverInfo' => $context->implementation->toArray(),
            'instructions' => $context->instructions,
        ]);
    }

    /**
     * Newest first; an unknown version is answered with the newest.
     *
     * @return list<string>
     */
    public static function versions(): array
    {
        return [...ProtocolVersion::initializeSupported(), ProtocolVersion::V2024_11_05->value];
    }
}
