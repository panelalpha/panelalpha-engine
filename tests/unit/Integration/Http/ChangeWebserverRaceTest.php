<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System;
use Tests\TestCase;

/**
 * Three switches at once (nginx, apache, openlitespeed) while apache is active: a switch that started while the active
 * state was read is the 409 a request that finds one running gets, never an "already active" 200.
 */
class ChangeWebserverRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_the_active_php_webserver_is_a_conflict_when_a_switch_started_meanwhile(): void
    {
        foreach ([
            ['/api/system/change-webserver', ['new_webserver' => 'apache']],
            ['/api/system/php-webserver', ['php_webserver' => 'apache']],
        ] as [$path, $body]) {
            $system = $this->system();
            $this->app->instance(System::class, $system);

            $this->putJson($path, $body)
                ->assertStatus(409)
                ->assertJsonPath('message', 'Change webserver script is already running');
            $this->assertSame([], $system->switches, $path);
        }
    }

    public function test_the_active_proxy_server_is_a_conflict_when_a_switch_started_meanwhile(): void
    {
        $system = $this->system();
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'nginx-proxy'])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Change webserver script is already running');
        $this->assertSame([], $system->switches);
    }

    public function test_without_a_switch_starting_the_active_one_still_answers_already_active(): void
    {
        $system = $this->system(startsMeanwhile: false);
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/change-webserver', ['new_webserver' => 'apache'])
            ->assertOk()
            ->assertJsonPath('message', "Webserver 'apache' is already active; nothing was changed");
        $this->assertSame([], $system->switches);
    }

    /** A system on apache behind nginx-proxy where, with $startsMeanwhile, another switch starts after the first look. */
    private function system(bool $startsMeanwhile = true): System
    {
        return new class ($startsMeanwhile) extends System {
            /** @var list<string> */
            public array $switches = [];

            private int $looks = 0;

            public function __construct(private bool $startsMeanwhile)
            {
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return $this->startsMeanwhile && $this->looks++ > 0;
            }

            public function isWebserverActive(string $webserver): bool
            {
                return $webserver === 'apache';
            }

            public function isProxyServerActive(string $proxyServer): bool
            {
                return $proxyServer === 'nginx-proxy';
            }

            public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
            {
                $this->switches[] = $newWebserver;
            }

            public function runChangeProxyServerScript(string $proxyServer, ?string $serialNumber = null): void
            {
                $this->switches[] = $proxyServer;
            }

            public function getLatestChangeWebserverInfo(): ?array
            {
                return ['exit_code' => null];
            }
        };
    }
}
