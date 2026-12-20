<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\McpActivityLogMiddleware;
use App\Mcp\ToolSearch\PagedToolSearch;
use App\Models\McpActivityLog;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\Server\Tool;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * execute_tools runs catalogue tools inside one tools/call, and answers as a
 * stream that only runs once the body is sent. The log must still name the
 * tools that ran, with their own outcomes, and be written after they did.
 */
class McpActivityLogMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        // mcp_activity_logs.token_id references it.
        Schema::connection('sqlite')->create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamps();
        });
        require_once database_path('migrations/2026_06_24_100001_create_mcp_activity_logs_table.php');
        (new \CreateMcpActivityLogsTable())->up();
        require_once database_path('migrations/2026_10_10_000000_add_project_to_mcp_activity_logs_table.php');
        (new \AddProjectToMcpActivityLogsTable())->up();
    }

    protected function tearDown(): void
    {
        Schema::connection('sqlite')->dropIfExists('mcp_activity_logs');
        Schema::connection('sqlite')->dropIfExists('personal_access_tokens');
        parent::tearDown();
    }

    /** @param array<string, mixed> $arguments */
    private function request(string $tool, array $arguments): Request
    {
        return Request::create('/mcp', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]));
    }

    public function test_a_direct_call_is_logged_as_itself(): void
    {
        $reply = new JsonResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'content' => [['type' => 'text', 'text' => 'boom']],
            'isError' => true,
        ]]);

        (new McpActivityLogMiddleware())->handle($this->request('project_get', ['name' => 'shop']), fn () => $reply);

        $row = McpActivityLog::sole();
        $this->assertSame('project_get', $row->tool_name);
        $this->assertSame('error', $row->status);
        $this->assertSame('boom', $row->error_message);
    }

    public function test_a_project_call_records_the_project_it_named(): void
    {
        $reply = new JsonResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'content' => [['type' => 'text', 'text' => '{}']],
            'isError' => false,
        ]]);

        (new McpActivityLogMiddleware())->handle($this->request('project_get', ['name' => 'shop']), fn () => $reply);

        $this->assertSame('shop', McpActivityLog::sole()->project);
    }

    /** A create names its project in the body, not the path: the row of the call that made it names it too. */
    public function test_a_create_records_the_project_it_named_whether_it_succeeded_or_not(): void
    {
        $ok = new JsonResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'content' => [['type' => 'text', 'text' => '{}']],
            'isError' => false,
        ]]);
        $failed = new JsonResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'content' => [['type' => 'text', 'text' => '{"status":422}']],
            'isError' => true,
        ]]);

        (new McpActivityLogMiddleware)->handle($this->request('project_create', ['name' => 'shop', 'runtime' => 'php_hosting']), fn () => $ok);
        (new McpActivityLogMiddleware)->handle($this->request('project_create', ['name' => 'blog']), fn () => $failed);
        (new McpActivityLogMiddleware)->handle($this->request('project_create_sync', ['name' => 'news']), fn () => $ok);
        (new McpActivityLogMiddleware)->handle($this->request('project_create', ['runtime' => 'container']), fn () => $ok);

        $this->assertSame(['shop', 'blog', 'news', null], McpActivityLog::query()->orderBy('id')->pluck('project')->all());
    }

    public function test_a_call_about_no_project_records_none(): void
    {
        $reply = new JsonResponse(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'content' => [['type' => 'text', 'text' => '{}']],
            'isError' => false,
        ]]);

        (new McpActivityLogMiddleware())->handle($this->request('firewall_status', []), fn () => $reply);

        $this->assertNull(McpActivityLog::sole()->project);
    }

    public function test_a_failed_direct_call_answered_as_a_plain_response_is_logged_as_an_error(): void
    {
        // What laravel/mcp's HttpTransport returns for a single reply: HTTP 200,
        // an Illuminate Response rather than a JsonResponse, isError in the body.
        $reply = response(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'content' => [['type' => 'text', 'text' => '{"status":422,"data":{"message":"The name field is required."}}']],
            'isError' => true,
        ]]), 200, ['Content-Type' => 'application/json']);

        (new McpActivityLogMiddleware())->handle($this->request('file_write', ['path' => 'a.txt']), fn () => $reply);

        $row = McpActivityLog::sole();
        $this->assertSame('file_write', $row->tool_name);
        $this->assertSame('error', $row->status);
        $this->assertStringContainsString('422', (string) $row->error_message);
    }

    public function test_execute_tools_is_logged_as_the_tools_it_ran_once_the_stream_is_sent(): void
    {
        $summary = json_encode(['ok' => false, 'results' => [
            ['name' => 'domain_list', 'content' => [['type' => 'text', 'text' => '[]']], 'isError' => false],
            ['name' => 'project_delete', 'content' => [['type' => 'text', 'text' => 'Tool [project_delete] was not found in the catalog.']], 'isError' => true],
        ]]);
        $stream = new StreamedResponse(function () use ($summary): void {
            echo 'data: ' . json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => []]) . "\n\n";
            echo 'data: ' . json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
                'content' => [['type' => 'text', 'text' => $summary]],
                'isError' => true,
            ]]) . "\n\n";
        });

        $request = $this->request('execute_tools', ['calls' => [
            ['name' => 'domain_list', 'arguments' => ['name' => 'shop']],
            ['name' => 'project_delete', 'arguments' => ['name' => 'shop']],
            ['name' => 'project_suspend', 'arguments' => ['name' => 'shop']],
        ]]);

        $response = (new McpActivityLogMiddleware())->handle($request, fn () => $stream);

        $this->assertSame(0, McpActivityLog::count(), 'nothing has run before the body is sent');

        ob_start();
        $response->sendContent();
        $body = ob_get_clean();

        $this->assertStringContainsString('project_delete', $body, 'the stream still reaches the client');

        $rows = McpActivityLog::orderBy('id')->get();
        $this->assertSame(['domain_list', 'project_delete'], $rows->pluck('tool_name')->all());
        $this->assertSame(['success', 'error'], $rows->pluck('status')->all());
        $this->assertSame(['name' => 'shop'], $rows[1]->input);
    }

    /**
     * A client that drops the stream ends the request before execute_tools answers: each call is on record as soon as
     * it returns.
     */
    public function test_each_call_execute_tools_runs_is_logged_as_it_returns_so_a_dropped_stream_keeps_it(): void
    {
        $countsSeen = [];
        $count = function () use (&$countsSeen): void {
            $countsSeen[] = McpActivityLog::count();
        };
        $catalog = new PagedToolSearch([$this->tool('domain_list', $count), $this->tool('domain_create', $count)]);
        $calls = [
            ['name' => 'domain_list', 'arguments' => ['name' => 'shop']],
            ['name' => 'domain_create', 'arguments' => ['name' => 'shop', 'domain' => 'a.example.com']],
        ];
        // The client is gone before the answer: nothing of the batch reaches the stream.
        $stream = new StreamedResponse(function () use ($catalog, $calls): void {
            $catalog->execute($calls, new McpRequest(['calls' => $calls]));
        });

        $response = (new McpActivityLogMiddleware())->handle($this->request('execute_tools', ['calls' => $calls]), fn () => $stream);
        ob_start();
        $response->sendContent();
        ob_end_clean();

        $this->assertSame([0, 1], $countsSeen, 'the first call was on record before the second one ran');
        $rows = McpActivityLog::orderBy('id')->get();
        $this->assertSame(['domain_list', 'domain_create'], $rows->pluck('tool_name')->all());
        $this->assertSame(['success', 'success'], $rows->pluck('status')->all());
        $this->assertSame(['name' => 'shop', 'domain' => 'a.example.com'], $rows[1]->input);
    }

    private function tool(string $name, \Closure $onRun): Tool
    {
        return new class ($name, $onRun) extends Tool
        {
            public function __construct(string $name, private readonly \Closure $onRun)
            {
                $this->name = $name;
            }

            public function handle(): McpResponse
            {
                ($this->onRun)();

                return McpResponse::text('{}');
            }
        };
    }

    public function test_execute_tools_that_ran_nothing_is_logged_as_itself(): void
    {
        $stream = new StreamedResponse(function (): void {
            echo 'data: ' . json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
                'content' => [['type' => 'text', 'text' => '{"ok":false,"error":{"kind":"OutputLimitExceeded"}}']],
                'isError' => true,
            ]]) . "\n\n";
        });

        $response = (new McpActivityLogMiddleware())->handle(
            $this->request('execute_tools', ['calls' => [['name' => 'file_download']]]),
            fn () => $stream
        );

        ob_start();
        $response->sendContent();
        ob_end_clean();

        $row = McpActivityLog::sole();
        $this->assertSame('execute_tools', $row->tool_name);
        $this->assertSame('error', $row->status);
    }
}
