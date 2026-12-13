<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\ApiTool;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Request;
use Tests\TestCase;

/**
 * A tool call with no body arguments (`tools/call` without `arguments`, or a tool whose arguments all go in the path)
 * makes its API request with an empty body of its own. A request made with no content reads php://input when asked
 * for its body, and under PHP-FPM that is the MCP call's JSON-RPC envelope: the endpoint then refused `jsonrpc`, `id`,
 * `method` and `params` as unknown fields of its body.
 */
class ApiToolEmptyBodyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Read before anything asks the request for its body, which would fill it from php://input.
        Route::post('/api/test-mcp/empty-body', fn (HttpRequest $r) => response()->json([
            'own_content' => (fn () => $this->content)->call($r),
        ]));
    }

    public function test_a_call_without_body_arguments_sends_an_empty_body_of_its_own(): void
    {
        $this->app->instance('request', HttpRequest::create('https://engine.example.test:2011/mcp', 'POST'));

        $tool = new class extends ApiTool
        {
            protected function method(): string
            {
                return 'POST';
            }

            protected function path(): string
            {
                return '/test-mcp/empty-body';
            }
        };

        $result = json_decode((string) $tool->handle(new Request([]))->content(), true);

        $this->assertSame('', $result['data']['own_content']);
    }
}
