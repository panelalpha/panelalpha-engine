<?php

namespace Tests\Integration\Exceptions;

use Tests\TestCase;

/**
 * Every /api answer is JSON, also when the request fails before a route
 * matched and the api group's JsonMiddleware ran: a wrong method answered
 * Laravel's HTML "Method Not Allowed" page (`POST /api/projects/{u}/push/diff`,
 * a GET route).
 */
class ApiErrorsAreJsonTest extends TestCase
{
    public function test_a_wrong_method_on_an_api_route_answers_json_without_an_accept_header(): void
    {
        $response = $this->call('POST', '/api/projects/shop/push/diff');

        $response->assertStatus(405);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertIsString($response->json('message'));
        $this->assertStringContainsString('POST', $response->json('message'));
    }

    public function test_an_unknown_api_path_is_404_whatever_the_method(): void
    {
        foreach ([['PUT', '/api/domains//php-directives'], ['POST', '/api/no-such-route'], ['DELETE', '/api/projects/shop/no-such-thing']] as [$method, $uri]) {
            $response = $this->call($method, $uri);

            $response->assertNotFound();
            $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
            $this->assertSame('Not Found', $response->json('message'), "{$method} {$uri}");
        }
    }

    public function test_an_unknown_api_path_without_a_token_stays_json(): void
    {
        $response = $this->call('GET', '/api/no-such-route');

        $response->assertUnauthorized();
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    /** The fallback answered a bare JSON string `"Not Found"`, unlike every other 404. */
    public function test_an_unknown_api_path_is_a_404_with_a_message(): void
    {
        $this->withoutMiddleware();

        foreach (['/api/no-such-route', '/api/wordpress/migrations/abc'] as $path) {
            $this->getJson($path)->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        }
    }
}
