<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A path that names one project never reaches another: a dot segment or an
 * encoded dot, slash or backslash is refused before routing, whatever the
 * proxy in front did or did not resolve.
 */
class PathEscapeRefusalTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    /** @return array<string, array{string, string}> */
    public static function escapes(): array
    {
        return [
            'encoded slashes in a value' => ['GET', '/api/projects/alice/settings/..%2F..%2Fbob'],
            'a WordPress option name' => ['GET', '/api/projects/alice/wp/options/..%2f..%2f..%2fbob'],
            'encoded dots and slashes' => ['DELETE', '/api/projects/alice/settings/%2E%2E%2F%2E%2E%2Fbob'],
            'encoded dots' => ['GET', '/api/projects/alice/%2e%2e/bob'],
            'a raw parent segment' => ['GET', '/api/projects/alice/../bob'],
            'a raw current segment' => ['PUT', '/api/projects/alice/./settings/serve'],
            'a parent segment last' => ['GET', '/api/projects/alice/..'],
            'an encoded backslash' => ['GET', '/api/projects/alice/settings/..%5c..%5cbob'],
            'the MCP endpoint' => ['POST', '/mcp/..%2Fapi'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function plainPaths(): array
    {
        return [
            'a project' => ['/api/projects/nobody'],
            'a dotted domain' => ['/api/projects/nobody/domains/shop.example.com'],
            'a hidden setting name' => ['/api/projects/nobody/settings/.env'],
            'dots inside a name' => ['/api/projects/nobody/settings/a..b'],
            'dots in the query only' => ['/api/projects/nobody/files/list?path=../x%2Fy'],
            'a double-encoded value' => ['/api/projects/nobody/settings/%252e%252e%252fbob'],
        ];
    }

    #[DataProvider('escapes')]
    public function test_a_path_that_could_leave_its_project_is_refused_before_routing(string $method, string $uri): void
    {
        $response = $this->call($method, $uri, server: ['HTTP_ACCEPT' => 'application/json']);

        $response->assertStatus(400);
        $response->assertJsonPath('code', 'path_escapes');
        $response->assertJsonPath('problems.0.field', 'path');
    }

    #[DataProvider('plainPaths')]
    public function test_a_path_that_names_one_place_reaches_its_route(string $uri): void
    {
        $response = $this->call('GET', $uri, server: ['HTTP_ACCEPT' => 'application/json']);

        $this->assertNotSame('path_escapes', $response->json('code'));
        $this->assertNotSame(400, $response->getStatusCode());
    }
}
