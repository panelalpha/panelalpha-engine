<?php

namespace App\Mcp;

use App\Mcp\Methods\Initialize;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\RequestHeader;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Symfony\Component\HttpFoundation\Response;

/**
 * The package's header check, also accepting `MCP-Protocol-Version: 2024-11-05`: mcp-remote sends the version
 * it negotiated, and {@see Initialize} negotiates 2024-11-05.
 */
final class LegacyProtocolHeaders extends ValidateMcpHeaders
{
    protected function unsupportedLegacyVersion(Request $request, mixed $id): ?Response
    {
        if (in_array($request->header(RequestHeader::PROTOCOL_VERSION->value), Initialize::versions(), true)) {
            return null;
        }

        return parent::unsupportedLegacyVersion($request, $id);
    }
}
