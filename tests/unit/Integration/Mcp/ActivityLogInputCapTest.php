<?php

namespace Tests\Integration\Mcp;

use App\Models\McpActivityLog;
use Tests\TestCase;

/**
 * A refused call is logged with whatever it sent and the rows are never pruned, so what a row keeps of the input is
 * capped, through the mutator both the MCP middleware and POST /api/mcp-activity-logs write with.
 */
class ActivityLogInputCapTest extends TestCase
{
    private static function stored(McpActivityLog $log): string
    {
        return (string) $log->getAttributes()['input'];
    }

    public function test_an_input_within_the_cap_is_kept_as_sent(): void
    {
        $input = ['name' => 'shop', 'note' => str_repeat('a', 4000), 'page' => 2];

        $log = new McpActivityLog(['input' => $input]);

        $this->assertSame($input, $log->input);
    }

    public function test_a_huge_argument_keeps_only_its_start_and_size(): void
    {
        $log = new McpActivityLog(['input' => ['per_page' => 5, 'junk' => str_repeat('x', 1000000)]]);

        $this->assertLessThanOrEqual(McpActivityLog::MAX_INPUT_BYTES, strlen(self::stored($log)));
        $this->assertSame(5, $log->input['per_page']);
        $this->assertSame(
            str_repeat('x', McpActivityLog::MAX_STRING_BYTES).'... '.McpActivityLog::TRUNCATED.' (1000000 bytes)',
            $log->input['junk']
        );
    }

    public function test_a_nested_huge_argument_is_cut_where_it_is(): void
    {
        $log = new McpActivityLog(['input' => ['calls' => [['name' => 'project_list', 'arguments' => ['junk' => str_repeat('é', 50000)]]]]]);

        $this->assertLessThanOrEqual(McpActivityLog::MAX_INPUT_BYTES, strlen(self::stored($log)));
        $this->assertSame('project_list', $log->input['calls'][0]['name']);
        $this->assertStringEndsWith(McpActivityLog::TRUNCATED.' (100000 bytes)', $log->input['calls'][0]['arguments']['junk']);
    }

    public function test_an_input_too_big_even_with_its_strings_cut_keeps_only_its_size(): void
    {
        $input = [];
        for ($i = 0; $i < 20000; $i++) {
            $input["k{$i}"] = $i;
        }

        $log = new McpActivityLog(['input' => $input]);

        $this->assertLessThanOrEqual(McpActivityLog::MAX_INPUT_BYTES, strlen(self::stored($log)));
        $this->assertSame([McpActivityLog::TRUNCATED], array_keys($log->input));
        $this->assertSame(strlen((string) json_encode($input)).' bytes', $log->input[McpActivityLog::TRUNCATED]);
    }
}
