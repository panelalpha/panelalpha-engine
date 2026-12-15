<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\System;
use App\System\Services\Webserver;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A domain added in the second a switch was asked for passed the switch check before the switch had started, and the
 * switch then moved the webserver links under it: a 500 "Server Error", and a cleanup that failed on `apachectl` the
 * account container no longer had. The create checks again under the vhost lock the switch starts under.
 */
class DomainCreateAsWebserverSwitchStartsTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_a_switch_that_starts_after_the_first_check_is_a_409_and_nothing_is_created_on_the_host(): void
    {
        $alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($alice, 'shop.test');
        // The switch starts once the create has passed its first check and stored its row.
        $this->app->instance(System::class, new class () extends System {
            public function isChangeWebserverScriptRunning(): bool
            {
                return Domain::query()->where('domain', 'blog.test')->exists();
            }
        });

        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
        $this->assertSame([], $this->broker->valuesOf('files.makeDirectories'));
    }
}
