<?php

namespace Tests\Integration\Mcp;

use App\Auth\TokenAbilities;
use App\Models\Admin;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * What a client sees over POST /mcp: every protocol version it may open with is answered with that version,
 * and the session it opens then lists and calls tools.
 */
class McpRouteHandshakeTest extends TestCase
{
    use InMemoryDatabase;

    private const ENGINE_URL = 'https://engine.example.test:2011';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.url' => self::ENGINE_URL, 'mcp-tools.tool_search' => true]);
        $this->token = Admin::rootAccount()->createToken('tests', TokenAbilities::build(api: false, mcp: true))->plainTextToken;
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function clients(): array
    {
        return [
            '2024-11-05, which sends no version header' => ['2024-11-05', []],
            '2024-11-05 behind mcp-remote, which sends the version it negotiated' => ['2024-11-05', ['MCP-Protocol-Version' => '2024-11-05']],
            '2025-03-26' => ['2025-03-26', []],
            '2025-06-18' => ['2025-06-18', ['MCP-Protocol-Version' => '2025-06-18']],
            '2025-11-25' => ['2025-11-25', ['MCP-Protocol-Version' => '2025-11-25']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('clients')]
    public function test_the_version_a_client_asks_for_is_answered_and_its_session_works(string $version, array $headers): void
    {
        $handshake = $this->rpc('initialize', [
            'protocolVersion' => $version,
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ])->assertOk();
        $this->assertSame($version, $handshake->json('result.protocolVersion'));
        $this->assertSame('PanelAlpha Engine', $handshake->json('result.serverInfo.name'));

        $listed = $this->rpc('tools/list', [], $headers)->assertOk();
        $this->assertContains('search_tools', array_column($listed->json('result.tools'), 'name'));
        $this->assertArrayNotHasKey('resultType', $listed->json('result'));

        $called = $this->rpc('tools/call', ['name' => 'search_tools', 'arguments' => ['query' => 'project_create']], $headers)->assertOk();
        $this->assertFalse($called->json('result.isError'));
        $this->assertStringContainsString('project_create', $called->json('result.content.0.text'));
    }

    /** execute_tools answers with several messages; a client that takes only JSON gets the last one, as JSON. */
    public function test_execute_tools_answers_json_to_a_client_that_accepts_only_json(): void
    {
        $call = ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => 'search_tools', 'arguments' => ['query' => 'project']]]]];

        $streamed = $this->rpc('tools/call', $call)->assertOk();
        $this->assertStringStartsWith('text/event-stream', (string) $streamed->headers->get('Content-Type'));

        $json = $this->rpc('tools/call', $call, ['Accept' => 'application/json'])->assertOk();
        $this->assertStringStartsWith('application/json', (string) $json->headers->get('Content-Type'));
        $this->assertSame(1, $json->json('id'));
        $this->assertArrayHasKey('content', $json->json('result'));
    }

    public function test_an_unknown_version_is_answered_with_the_newest_initialize_version(): void
    {
        $handshake = $this->rpc('initialize', ['protocolVersion' => '2023-01-01', 'capabilities' => []])->assertOk();

        $this->assertSame('2025-11-25', $handshake->json('result.protocolVersion'));
    }

    public function test_a_version_header_naming_an_unknown_version_is_refused(): void
    {
        $this->rpc('tools/list', [], ['MCP-Protocol-Version' => '2023-01-01'])
            ->assertStatus(400)
            ->assertJsonPath('error.message', 'Unsupported protocol version')
            ->assertJsonPath('error.data.requested', '2023-01-01');
    }

    /** OPTIONS and every 405 agree on `Allow: POST`, with a JSON body rather than the framework's HTML page. */
    public function test_every_method_but_post_is_the_same_json_405_allowing_post(): void
    {
        foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $response = $this->call($method, '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);

            $this->assertSame(405, $response->getStatusCode(), $method);
            $this->assertSame('POST', $response->headers->get('Allow'), $method);
            if ($method !== 'HEAD') {
                $this->assertSame('The MCP endpoint takes JSON-RPC over POST only.', $response->json('message'), $method);
            }
        }
    }

    public function test_a_request_without_an_origin_is_answered(): void
    {
        $this->rpc('tools/list', [])->assertOk()->assertJsonPath('jsonrpc', '2.0');
    }

    public function test_a_request_from_the_engines_own_origin_is_answered(): void
    {
        $this->rpc('tools/list', [], ['Origin' => self::ENGINE_URL])->assertOk()->assertJsonPath('jsonrpc', '2.0');
    }

    public function test_a_request_from_another_origin_is_refused(): void
    {
        $this->rpc('tools/list', [], ['Origin' => 'https://elsewhere.example.test'])->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $headers
     */
    private function rpc(string $method, array $params, array $headers = []): TestResponse
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->token];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.str_replace('-', '_', strtoupper($name))] = $value;
        }

        return $this->call('POST', '/mcp', [], [], [], $server, $body);
    }
}
