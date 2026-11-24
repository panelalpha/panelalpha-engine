<?php

namespace Tests\Integration\Console;

use App\Models\Setting;
use App\System\Services\Webserver;
use ReflectionProperty;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** `system:webserver:update` and `system:lscache` act on a LiteSpeed webserver only, and refuse on nginx-proxy. */
class LiteSpeedOnlyCommandsTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::flushCache();
        $this->runningWebserver('nginx-proxy');
    }

    protected function tearDown(): void
    {
        $this->runningWebserver(null);
        Setting::flushCache();
        parent::tearDown();
    }

    public function test_webserver_update_is_refused_on_nginx_proxy(): void
    {
        $this->artisan('system:webserver:update client_max_body_size 8m')
            ->expectsOutput('Only a LiteSpeed webserver has config entries to set; this engine runs nginx-proxy.')
            ->assertExitCode(1);
    }

    public function test_lscache_is_refused_on_nginx_proxy_and_stores_nothing(): void
    {
        $this->artisan('system:lscache')
            ->expectsOutput('LiteSpeed cache needs a LiteSpeed webserver; this engine runs nginx-proxy, so nothing serves it.')
            ->doesntExpectOutput('LS cache is enabled')
            ->assertExitCode(1);
        $this->artisan('system:lscache --enable')
            ->doesntExpectOutput('LS cache config rebuilt.')
            ->assertExitCode(1);

        $this->assertFalse(Setting::exists('disable-lscache'));
    }

    private function runningWebserver(?string $slug): void
    {
        (new ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $slug);
    }
}
