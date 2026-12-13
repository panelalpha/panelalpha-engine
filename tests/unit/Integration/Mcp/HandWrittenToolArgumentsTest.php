<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\MetricsLatestTool;
use App\Mcp\Tools\ProjectListSummaryTool;
use Laravel\Mcp\Request as McpRequest;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The two tools written by hand take no arguments. They ignored one: project_list_summary {"name": "x"} answered every
 * project as if it had filtered them, while every API tool refuses an argument it does not take.
 */
class HandWrittenToolArgumentsTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_an_argument_is_refused_as_an_api_tool_refuses_one(): void
    {
        foreach ([new ProjectListSummaryTool, new MetricsLatestTool] as $tool) {
            $payload = $this->refusal($tool, ['name' => 'alice', 'zzz' => 1]);

            $this->assertSame(422, $payload['status'], $tool::class);
            $this->assertSame('unknown_field', $payload['data']['problems'][0]['code']);
            $this->assertSame('name', $payload['data']['problems'][0]['field']);
            $this->assertSame('zzz', $payload['data']['problems'][1]['field']);
            $this->assertSame('`name` is not an argument of this tool.', $payload['data']['message']);
        }
    }

    public function test_a_call_without_arguments_still_answers(): void
    {
        $this->makeUser('alice');

        $response = (new ProjectListSummaryTool)->handle(new McpRequest);

        $this->assertFalse($response->isError());
        $this->assertSame(['alice'], array_column(json_decode((string) $response->content(), true)['projects'], 'name'));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function refusal(ProjectListSummaryTool|MetricsLatestTool $tool, array $arguments): array
    {
        $response = $tool->handle(new McpRequest($arguments));
        $this->assertTrue($response->isError(), $tool::class.' took an argument it does not have');

        return json_decode((string) $response->content(), true);
    }
}
