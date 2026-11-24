<?php

namespace Tests\Integration\Mcp;

use App\Mcp\McpRateLimit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Past its budget the MCP endpoint still speaks JSON-RPC, so a client can tell a rate limit from a broken transport. */
class McpRateLimitTest extends TestCase
{
    public function test_the_refusal_is_a_json_rpc_error_for_the_request_it_refuses(): void
    {
        $limit = RateLimiter::limiter('mcp')($this->call7());
        $response = ($limit->responseCallback)($this->call7(), ['Retry-After' => 42, 'X-RateLimit-Limit' => 60]);

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('42', $response->headers->get('Retry-After'));
        $this->assertSame([
            'jsonrpc' => '2.0',
            'id' => 7,
            'error' => [
                'code' => McpRateLimit::ERROR_CODE,
                'message' => 'Rate limited: 60 requests a minute per token. Retry after 42 seconds.',
                'data' => ['retry_after' => 42, 'limit_per_minute' => 60],
            ],
        ], $response->getData(true));
    }

    public function test_a_body_without_an_id_is_answered_with_a_null_id(): void
    {
        $request = Request::create('/mcp', 'POST', [], [], [], [], 'not json');

        $this->assertNull(McpRateLimit::refusal($request, ['Retry-After' => 1])->getData(true)['id']);
    }

    private function call7(): Request
    {
        return Request::create('/mcp', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'search_tools'],
        ]));
    }
}
