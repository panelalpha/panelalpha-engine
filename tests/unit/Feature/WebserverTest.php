<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * @depends Tests\Feature\ApiTokenTest::test_create_api_token
 * @depends Tests\Feature\SystemTest::test_get_system_info
 */
class WebserverTest extends TestCase
{
    public function test_get_webserver_system_info(): void
    {
        $this->authenticate();
        $response = $this->getJson('/api/system/info');
        $response->assertStatus(200);

        $webserver = $response->json('data.webserver');
        $this->assertNotNull($webserver, 'data.webserver is missing from system info');
        $this->assertIsArray($webserver);
        $this->assertArrayHasKey('name', $webserver);
        $this->assertNotNull($webserver['name']);
    }

    public function test_get_available_php_versions(): void
    {
        $this->authenticate();
        $response = $this->getJson('/api/php/available-versions');
        $response->assertStatus(200);

        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertGreaterThan(0, count($data), 'Expected at least one available PHP version');
    }

    public function test_reject_invalid_webserver_change(): void
    {
        $this->authenticate();
        $response = $this->putJson('/api/system/change-webserver', [
            'webserver' => 'not-a-real-webserver-xyz',
        ]);
        $this->assertContains($response->getStatusCode(), [400, 422]);
    }

    public function test_reject_unknown_webserver_change(): void
    {
        $this->authenticate();
        $response = $this->putJson('/api/system/change-webserver', [
            'new_webserver' => 'caddy',
        ]);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['new_webserver']);
    }

    public function test_get_the_request_flow(): void
    {
        $this->authenticate();
        $response = $this->getJson('/api/system/webserver');
        $response->assertStatus(200);

        $this->assertSame('nginx-proxy', $response->json('data.proxy_server'));
        $this->assertContains($response->json('data.php_webserver'), ['account', 'apache', 'nginx', 'litespeed', 'openlitespeed']);
        $this->assertContains($response->json('data.php.runtime'), ['php-fpm', 'lsphp']);
        $this->assertIsArray($response->json('data.php.versions'));
        $this->assertSame($response->json('data.php_webserver'), $this->getJson('/api/system/info')->json('data.webserver.php_webserver'));
    }

    public function test_reject_a_php_webserver_that_is_not_one(): void
    {
        $this->authenticate();
        foreach (['nginx-proxy', 'not-a-real-webserver-xyz'] as $value) {
            $response = $this->putJson('/api/system/php-webserver', ['php_webserver' => $value]);
            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['php_webserver']);
        }
    }

    public function test_reject_empty_webserver_config_update(): void
    {
        $this->authenticate();
        $response = $this->putJson('/api/system/webserver-config', []);
        $this->assertContains($response->getStatusCode(), [400, 422]);
    }
}
