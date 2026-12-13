<?php

namespace Tests\Integration\Mcp;

use App\Mcp\Tools\Api\Containers\ContainerServiceLogsTool;
use App\Mcp\Tools\Api\Domains\SslCertRequestTool;
use App\Mcp\Tools\Api\WPCLI\WpConfigSetTool;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A path argument fills one segment of the endpoint's path. ssl_cert_request with domain "../../../../etc/passwd"
 * reached another route and answered with the framework's "The POST method is not supported for route …" instead
 * of a refusal of the argument.
 */
class PathArgumentSegmentTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_path_argument_that_is_not_one_segment_is_refused_before_any_call(): void
    {
        foreach (['../../../../etc/passwd', 'shop.test/x', '..', '.', 'a\\b'] as $domain) {
            $payload = $this->refusal(app(SslCertRequestTool::class)->handle(new McpRequest(['name' => 'alice', 'domain' => $domain, 'dry_run' => true])));

            $this->assertSame(422, $payload['status'], $domain);
            $this->assertSame('domain', $payload['data']['problems'][0]['field']);
            $this->assertSame('domain_invalid', $payload['data']['problems'][0]['code']);
            $this->assertStringNotContainsString('route', $payload['data']['message']);
        }

        $payload = $this->refusal(app(ContainerServiceLogsTool::class)->handle(new McpRequest(['name' => 'alice', 'service' => '..'])));
        $this->assertSame('service_invalid', $payload['data']['problems'][0]['code']);
    }

    /**
     * One segment, but outside the route's own constraint: no route takes the path, and the router's "The PUT method is
     * not supported for route …" came back where REST answers 404.
     */
    public function test_a_path_argument_outside_the_routes_constraint_is_answered_as_rest_answers_it(): void
    {
        $payload = $this->refusal(app(WpConfigSetTool::class)->handle(new McpRequest(['name' => 'alice', 'constant' => 'a-b', 'value' => 'x'])));

        $this->assertSame(404, $payload['status']);
        $this->assertSame('Not Found', $payload['data']['message']);
    }

    /** @return array<string, mixed> */
    private function refusal(Response $response): array
    {
        $this->assertTrue($response->isError());
        $payload = json_decode((string) $response->content(), true);
        $this->assertIsArray($payload, (string) $response->content());

        return $payload;
    }
}
