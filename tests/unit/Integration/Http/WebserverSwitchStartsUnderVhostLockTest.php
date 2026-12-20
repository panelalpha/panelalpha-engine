<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\VhostLock;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A domain create checks for a running switch under the vhost lock and holds it while it writes its vhosts. A switch
 * started while a create held it moved the webserver links under that create; started under the lock, it waits.
 */
class WebserverSwitchStartsUnderVhostLockTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        $this->bootInMemoryDatabase();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        parent::tearDown();
    }

    public function test_a_proxy_server_switch_starts_under_the_vhost_lock(): void
    {
        $system = $this->switchingSystem();
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/proxy-server', ['proxy_server' => 'apache'])->assertOk();

        $this->assertSame([['apache', true]], $system->started);
    }

    public function test_a_php_webserver_switch_starts_under_the_vhost_lock(): void
    {
        $system = $this->switchingSystem();
        $this->app->instance(System::class, $system);

        $this->putJson('/api/system/php-webserver', ['php_webserver' => 'apache'])->assertOk();

        $this->assertSame([['apache', true]], $system->started);
    }

    /** No switch runs and nothing is active yet; each start records whether the vhost lock was held meanwhile. */
    private function switchingSystem(): System
    {
        return new class () extends System {
            /** @var list<array{string, bool}> */
            public array $started = [];

            public function isChangeWebserverScriptRunning(): bool
            {
                return false;
            }

            public function isWebserverActive(string $webserver): bool
            {
                return false;
            }

            public function isProxyServerActive(string $proxyServer): bool
            {
                return false;
            }

            public function runChangeWebserverScript(string $newWebserver, ?string $serialNumber = null): void
            {
                $this->started[] = [$newWebserver, self::vhostLockHeld()];
            }

            public function runChangeProxyServerScript(string $proxyServer, ?string $serialNumber = null): void
            {
                $this->started[] = [$proxyServer, self::vhostLockHeld()];
            }

            public function getLatestChangeWebserverInfo(): ?array
            {
                return ['exit_code' => null];
            }

            private static function vhostLockHeld(): bool
            {
                $lock = Cache::lock(VhostLock::KEY, 1);
                if ($lock->get()) {
                    $lock->release();

                    return false;
                }

                return true;
            }
        };
    }
}
