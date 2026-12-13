<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use App\System;
use Tests\TestCase;

/**
 * A refusal about the engine's state rather than a request field is a 409 with
 * a message and no field, as other state refusals are.
 */
class EngineStateRefusalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_disabled_lighthouse_is_a_conflict(): void
    {
        Setting::setRuntimeSettings(['disable-lighthouse' => '1']);

        $this->postJson('/api/lighthouse/generate-report', ['url' => 'https://shop.example/'])
            ->assertStatus(409)
            ->assertExactJson(['message' => 'lighthouse service is disabled']);
    }

    public function test_a_webserver_change_already_running_is_a_conflict(): void
    {
        $this->app->instance(System::class, new class () extends System {
            public function __construct()
            {
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return true;
            }

            public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
            {
                throw new \LogicException('a second change must not start');
            }
        });

        $this->putJson('/api/system/change-webserver', ['new_webserver' => 'nginx-proxy'])
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Change webserver script is already running']);
    }

    /**
     * Mid-switch the (Open)LiteSpeed admin command would run against a webserver
     * being stopped, so both LiteSpeed panel endpoints wait instead.
     */
    public function test_the_webserver_panel_password_and_config_wait_for_a_running_webserver_switch(): void
    {
        $this->app->instance(System::class, new class () extends System {
            public function __construct()
            {
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return true;
            }
        });

        $this->putJson('/api/system/reset-webserver-panel-password')
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');
        $this->putJson('/api/system/webserver-config', ['serial_number' => 'ABC'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');
    }
}
