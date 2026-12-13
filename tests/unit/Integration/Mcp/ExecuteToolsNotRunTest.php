<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Servers\EngineServer;
use Tests\TestCase;

/** On the Engine MCP, execute_tools stops at the first failing call and names each call it did not run. */
class ExecuteToolsNotRunTest extends TestCase
{
    public function test_the_calls_after_a_failing_one_are_named_as_not_run(): void
    {
        config(['mcp-tools.tool_search' => true]);

        // No `name` argument: mysql_database_list's own validation fails, without a project to exist.
        $out = $this->callExecuteTools([
            ['name' => 'mysql_database_list', 'arguments' => (object) []],
            ['name' => 'mysql_database_list', 'arguments' => (object) []],
            ['name' => 'project_list', 'arguments' => (object) []],
        ]);

        $this->assertFalse($out['ok']);
        $this->assertCount(1, $out['results']);
        $this->assertSame(0, $out['stopped_at'] ?? null);
        $this->assertSame([
            ['index' => 1, 'name' => 'mysql_database_list'],
            ['index' => 2, 'name' => 'project_list'],
        ], $out['not_run'] ?? null);
        $this->assertStringContainsString('were not run', $out['message'] ?? '');
    }

    public function test_a_failing_last_call_lists_nothing_as_not_run(): void
    {
        config(['mcp-tools.tool_search' => true]);

        $out = $this->callExecuteTools([['name' => 'mysql_database_list', 'arguments' => (object) []]]);

        $this->assertFalse($out['ok']);
        $this->assertCount(1, $out['results']);
        $this->assertArrayNotHasKey('not_run', $out);
    }

    /**
     * @param  list<array<string, mixed>>  $calls
     * @return array<string, mixed> the JSON execute_tools put in its text
     */
    private function callExecuteTools(array $calls): array
    {
        $transport = new class implements \Laravel\Mcp\Server\Contracts\Transport
        {
            /** @var array<int, string> */
            public array $sent = [];

            public function onReceive(\Closure $handler): void {}

            public function run() {}

            public function send(string $message): void
            {
                $this->sent[] = $message;
            }

            // execute_tools answers as a stream; the reply is its last message.
            public function stream(\Closure $stream): void
            {
                $stream();
            }
        };

        $server = new EngineServer($transport);
        $server->start();
        $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'tools/call',
            'params' => ['name' => 'execute_tools', 'arguments' => ['calls' => $calls]],
        ], JSON_THROW_ON_ERROR));

        $reply = json_decode((string) end($transport->sent), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('error', $reply, json_encode($reply));

        return json_decode($reply['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    }
}
