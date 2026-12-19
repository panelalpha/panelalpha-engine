<?php

namespace Tests\Integration\Mcp;

use App\Lib\Http\OutboundUrl;
use App\Mcp\Tools\Api\System\SystemEximConfigGetTool;
use App\Mcp\Tools\Api\System\SystemEximConfigSetTool;
use App\Models\Setting;
use App\Rules\RelayHost;
use App\System;
use App\System\Services\Exim;
use Laravel\Mcp\Request as McpRequest;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * REST takes the GET answer back as it is, `<secret>_set` flags included, but system_exim_config_set refused those
 * flags as unknown arguments, so the object system_exim_config_get returned could not be saved back.
 */
class EximConfigRoundTripTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware();
        Setting::set('exim', json_encode([
            'smarthost_provider' => 'smtp',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => '587',
            'smtp_username' => 'mailer',
            'smtp_password' => 'hunter2',
        ]));
        $system = $this->createStub(System::class);
        $system->method('exim')->willReturn(new class ($system) extends Exim {
            protected function writeEximConfig(): void {}
        });
        $this->app->instance(System::class, $system);
        OutboundUrl::setResolverForTests(static fn (string $host): array => [TestNetwork::public(25)]);
        RelayHost::resolveInMailServerWith(static fn (string $host): array => []);
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        RelayHost::resolveInMailServerWith(null);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_the_object_the_get_tool_returns_is_saved_back_by_the_set_tool(): void
    {
        // The tool wraps the API answer as {status, data}, and the API answers {data: config}.
        $read = json_decode((string) (new SystemEximConfigGetTool)->handle(new McpRequest([]))->content(), true);
        $config = $read['data']['data'];
        $this->assertArrayHasKey('sendgrid_api_token_set', $config, json_encode($read));

        $result = json_decode((string) (new SystemEximConfigSetTool)->handle(new McpRequest($config))->content(), true);

        $this->assertSame(200, $result['status'] ?? null, json_encode($result));
        $this->assertSame('hunter2', Setting::getEximConfig()['smtp_password']);
        $this->assertSame('smtp.example.com', Setting::getEximConfig()['smtp_host']);
    }
}
