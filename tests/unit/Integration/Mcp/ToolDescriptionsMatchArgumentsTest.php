<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\ApiTool;
use App\Mcp\Tools\Api\Files\FileWriteTool;
use App\Mcp\Tools\Api\Projects\EnvVarListTool;
use App\Mcp\Tools\Api\Projects\ProjectSourceSetTool;
use App\Mcp\Tools\Api\Tasks\TaskLogListTool;
use Illuminate\JsonSchema\JsonSchema;
use Tests\TestCase;

/** A tool can be called the way its own description says. */
class ToolDescriptionsMatchArgumentsTest extends TestCase
{
    public function test_env_var_list_does_not_offer_the_reveal_it_does_not_take(): void
    {
        $tool = new EnvVarListTool;

        $this->assertArrayNotHasKey('reveal', $this->arguments($tool));
        $this->assertStringNotContainsString('reveal=1', $tool->description());
        $this->assertStringContainsString('This tool never reveals the values.', $tool->description());
    }

    public function test_task_log_list_says_since_is_sent_as_a_string(): void
    {
        $since = $this->arguments(new TaskLogListTool)['since'];

        $this->assertSame('string', $since['type']);
        $this->assertStringContainsString('as a string: "1794523990"', $since['description']);
    }

    public function test_file_write_offers_a_path_under_a_domain_docroot(): void
    {
        $this->assertStringContainsString('/example.com/public_html/index.php', $this->arguments(new FileWriteTool)['path']['description']);
    }

    public function test_project_source_set_offers_only_the_source_types_it_takes(): void
    {
        $source = $this->arguments(new ProjectSourceSetTool)['source'];

        $this->assertStringContainsString('One of: git, archive, project, template, backup, image.', $source['properties']['type']['description']);
        $this->assertSame([], array_intersect(['title', 'admin', 'locale', 'version'], array_keys($source['properties'])));
    }

    /** @return array<string, array<string, mixed>> */
    private function arguments(ApiTool $tool): array
    {
        return JsonSchema::object($tool->schema(...))->toArray()['properties'] ?? [];
    }
}
