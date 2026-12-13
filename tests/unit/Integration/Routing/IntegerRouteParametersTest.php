<?php

namespace Tests\Integration\Routing;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

// A route parameter that its action types as int (`GET /api/tasks/None`) must
// only match digits, and no more of them than an int holds, so anything else
// is an ordinary 404 rather than a TypeError.
class IntegerRouteParametersTest extends TestCase
{
    /** @return list<string> "METHOD uri {param}" for every int parameter without a numeric constraint */
    private function unconstrainedIntParameters(): array
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $action = $route->getAction('uses');
            if (! is_string($action) || ! str_contains($action, '@')) {
                continue;
            }
            [$class, $method] = explode('@', $action, 2);
            if (! method_exists($class, $method)) {
                continue;
            }
            $names = $route->parameterNames();
            foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (! $type instanceof ReflectionNamedType || $type->getName() !== 'int') {
                    continue;
                }
                if (! in_array($parameter->getName(), $names, true)) {
                    continue;
                }
                $pattern = $route->wheres[$parameter->getName()] ?? null;
                if ($pattern === null || preg_match('/^(?:'.$pattern.')$/', 'None') === 1
                    || preg_match('/^(?:'.$pattern.')$/', '99999999999999999999') === 1) {
                    $missing[] = implode('|', $route->methods()).' '.$route->uri().' {'.$parameter->getName().'}';
                }
            }
        }

        return $missing;
    }

    public function test_every_int_route_parameter_only_matches_digits(): void
    {
        $this->assertSame([], $this->unconstrainedIntParameters());
    }

    public function test_an_id_too_long_for_an_int_is_a_404_not_a_500(): void
    {
        $this->withoutMiddleware();
        $id = '99999999999999999999';

        $this->putJson("/api/api-tokens/{$id}/revoke")->assertNotFound();
        $this->deleteJson("/api/api-tokens/{$id}")->assertNotFound();
        $this->putJson("/api/mcp-tokens/{$id}/revoke")->assertNotFound();
        $this->deleteJson("/api/mcp-tokens/{$id}")->assertNotFound();
        $this->deleteJson("/api/system/images/{$id}")->assertNotFound();
        $this->deleteJson("/api/wordpress/migrations/{$id}")->assertNotFound();
        $this->getJson("/api/tasks/{$id}")->assertNotFound();
    }

    public function test_a_non_numeric_task_id_is_a_404_not_a_500(): void
    {
        $this->withoutMiddleware();

        $this->getJson('/api/tasks/None')->assertNotFound();
        $this->getJson('/api/tasks/None/logs')->assertNotFound();
        // No task route matches, so the POST gets what any unknown /api POST gets: 405 beside the GET fallback route,
        // 404 once unknown /api paths answer 404 for every method. Never a 500.
        $this->assertContains($this->postJson('/api/tasks/None/cancel')->getStatusCode(), [404, 405]);
    }
}
