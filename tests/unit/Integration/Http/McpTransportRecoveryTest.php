<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\McpTransportMiddleware;
use App\Mcp\McpSessions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The Engine MCP transport: a client holding a stale `Mcp-Session-Id` can initialize again, and a refused batch or
 * fractional id says what to send instead.
 */
class McpTransportRecoveryTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_initialize_with_a_stale_session_id_is_served(): void
    {
        [$response, $served] = $this->send(
            $this->message('initialize', 1),
            [McpTransportMiddleware::SESSION_HEADER => 'h44amcp-s1']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($served, 'initialize starts a new session and must reach the server');
    }

    public function test_a_stale_session_id_on_another_method_says_how_to_start_over(): void
    {
        [$response, $served] = $this->send(
            $this->message('tools/list', 3),
            [McpTransportMiddleware::SESSION_HEADER => 'h44amcp-s1']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse($served);
        $this->assertStringContainsString('initialize', $response->getData(true)['error']['message']);
    }

    public function test_a_batch_is_refused_with_one_message_per_request(): void
    {
        $batch = '['.$this->message('tools/list', 1).','.$this->message('tools/list', 2).']';

        [$response, $served] = $this->send($batch);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($served);
        $this->assertSame(McpTransportMiddleware::INVALID_REQUEST, $response->getData(true)['error']['code']);
        $this->assertStringContainsString('batches are not supported', $response->getData(true)['error']['message']);
    }

    public function test_a_fractional_id_is_refused_naming_the_allowed_types(): void
    {
        [$response, $served] = $this->send('{"jsonrpc":"2.0","id":2.5,"method":"tools/list","params":{}}');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($served);
        $this->assertStringContainsString('string or an integer', $response->getData(true)['error']['message']);
    }

    /** It decodes as a float. */
    public function test_an_integer_id_too_big_for_the_engine_is_refused_naming_the_range(): void
    {
        [$response, $served] = $this->send('{"jsonrpc":"2.0","id":9223372036854775808,"method":"tools/list","params":{}}');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($served);
        $this->assertStringContainsString('outside -9223372036854775808 to 9223372036854775807', $response->getData(true)['error']['message']);
    }

    public function test_an_integer_and_a_string_id_are_still_served(): void
    {
        $this->assertTrue($this->send($this->message('tools/list', 2))[1]);
        $this->assertTrue($this->send('{"jsonrpc":"2.0","id":"a-1","method":"tools/list","params":{}}')[1]);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{0: Response, 1: bool}
     */
    private function send(string $body, array $headers = []): array
    {
        $request = Request::create('/mcp', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $reached = false;
        $next = function () use (&$reached): Response {
            $reached = true;

            return new Response('{"jsonrpc":"2.0","id":"1","result":{}}', 200, ['Content-Type' => 'application/json']);
        };

        $response = (new McpTransportMiddleware(new McpSessions))->handle($request, $next);

        return [$response, $reached];
    }

    private function message(string $method, int $id): string
    {
        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => []], JSON_THROW_ON_ERROR);
    }
}
