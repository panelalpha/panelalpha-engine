<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\ApiTool;
use Illuminate\JsonSchema\JsonSchema;
use Tests\TestCase;

/** An argument without a rule is refused as unknown, so every argument a schema offers must have one. */
class ApiToolArgumentRulesTest extends TestCase
{
    public function test_every_schema_argument_of_every_generated_tool_has_a_rule(): void
    {
        $missing = [];
        foreach (require base_path('app/Mcp/Tools/Api/generated-tools.php') as $class) {
            $tool = app($class);
            $arguments = array_keys(JsonSchema::object($tool->schema(...))->toArray()['properties'] ?? []);
            $ruled = array_keys((new \ReflectionMethod(ApiTool::class, 'rules'))->invoke($tool));
            foreach (array_diff($arguments, $ruled) as $argument) {
                $missing[] = $tool->name() . '.' . $argument;
            }
        }

        $this->assertSame([], $missing);
    }
}
