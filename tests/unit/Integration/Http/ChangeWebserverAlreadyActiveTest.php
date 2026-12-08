<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System;
use Tests\TestCase;

/**
 * Asking for the PHP webserver already active must not rebuild every project; PUT /system/php-webserver and its
 * deprecated spelling PUT /system/change-webserver switch the same way.
 */
class ChangeWebserverAlreadyActiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_the_active_webserver_answers_at_once_without_running_the_switch(): void
    {
        $system = $this->system(active: 'account');
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/change-webserver', ['new_webserver' => 'nginx-proxy'])
            ->assertOk()
            ->assertExactJson([
                'message' => "Webserver 'nginx-proxy' is already active; nothing was changed",
                'data' => ['exit_code' => 0],
            ]);
        $this->assertSame([], $system->switches);
    }

    public function test_a_webserver_that_is_not_active_is_switched(): void
    {
        $system = $this->system(active: null);
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/change-webserver', ['new_webserver' => 'nginx-proxy'])
            ->assertOk()
            ->assertExactJson(['data' => ['exit_code' => 0]]);
        $this->assertSame(['account'], $system->switches);
    }

    public function test_a_php_server_behind_the_front_is_switched_to(): void
    {
        $system = $this->system(active: 'account');
        $this->app->instance(System::class, $system);

        foreach (['apache', 'nginx', 'litespeed', 'openlitespeed'] as $server) {
            $this->putJson('/api/system/change-webserver', ['new_webserver' => $server])->assertOk();
        }
        $this->assertSame(['apache', 'nginx', 'litespeed', 'openlitespeed'], $system->switches);
    }

    public function test_account_names_apache_in_each_account_container_as_nginx_proxy_does(): void
    {
        $system = $this->system(active: 'account');
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/change-webserver', ['new_webserver' => 'account'])
            ->assertOk()
            ->assertJsonPath('message', "Webserver 'nginx-proxy' is already active; nothing was changed");
        $this->assertSame([], $system->switches);
    }

    public function test_the_php_webserver_is_chosen_by_its_own_name(): void
    {
        $system = $this->system(active: 'account');
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/php-webserver', ['php_webserver' => 'account'])
            ->assertOk()
            ->assertExactJson([
                'message' => "PHP webserver 'account' is already active; nothing was changed",
                'data' => ['exit_code' => 0],
            ]);
        foreach (['apache', 'nginx', 'litespeed', 'openlitespeed'] as $server) {
            $this->putJson('/api/system/php-webserver', ['php_webserver' => $server])
                ->assertOk()
                ->assertExactJson(['data' => ['exit_code' => 0]]);
        }
        $this->assertSame(['apache', 'nginx', 'litespeed', 'openlitespeed'], $system->switches);
    }

    public function test_the_new_name_takes_no_proxy_server_and_no_unknown_webserver(): void
    {
        $system = $this->system(active: 'account');
        $this->app->instance(System::class, $system);

        foreach (['nginx-proxy', 'caddy', ''] as $value) {
            $this->putJson('/api/system/php-webserver', ['php_webserver' => $value])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['php_webserver']);
        }
        $this->putJson('/api/system/php-webserver', ['php_webserver' => 'nginx', 'serial_number' => 'ABC'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.serial_number.0', 'Serial number is only supported when switching to LiteSpeed');
        $this->assertSame([], $system->switches);
    }

    private function system(?string $active): System
    {
        return new class ($active) extends System {
            /** @var list<string> */
            public array $switches = [];

            public function __construct(private ?string $active)
            {
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return false;
            }

            public function isWebserverActive(string $webserver): bool
            {
                return $webserver === $this->active;
            }

            public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
            {
                $this->switches[] = $newWebserver;
            }

            public function getLatestChangeWebserverInfo(): ?array
            {
                return ['exit_code' => 0];
            }
        };
    }
}
