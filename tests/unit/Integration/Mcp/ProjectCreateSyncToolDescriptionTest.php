<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\Projects\ProjectCreateSyncTool;
use Tests\TestCase;

/** The tool sends a template when the caller leaves it out, and its description says which. */
class ProjectCreateSyncToolDescriptionTest extends TestCase
{
    public function test_the_description_names_the_template_the_tool_sends_for_a_bare_name(): void
    {
        $tool = new ProjectCreateSyncTool;
        $defaults = (new \ReflectionMethod($tool, 'defaults'))->invoke($tool);

        $this->assertSame('dind', $defaults['template'] ?? null);
        $this->assertStringContainsString('the MCP tool sends dind when `template` is omitted', $tool->description());
    }
}
