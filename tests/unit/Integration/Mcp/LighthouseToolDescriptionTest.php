<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\Lighthouse\LighthouseReportCreateTool;
use Illuminate\JsonSchema\JsonSchema;
use Tests\TestCase;

/** The report measures only this engine's own domains, and the tool says so rather than offering an outside example. */
class LighthouseToolDescriptionTest extends TestCase
{
    public function test_the_tool_says_the_url_must_be_hosted_on_this_engine(): void
    {
        $tool = new LighthouseReportCreateTool;
        $url = JsonSchema::object($tool->schema(...))->toArray()['properties']['url']['description'] ?? '';

        $this->assertStringContainsString('must be a domain hosted here', $tool->description());
        $this->assertStringContainsString('A page on a domain hosted on this engine.', $url);
        $this->assertStringNotContainsString('example.com', $url);
    }
}
