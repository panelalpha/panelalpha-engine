<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\System\Services\Webserver;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/** A name the panel's own project holds is refused as the panel's address, not as a domain that already exists. */
class DomainPanelAddressHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PANEL_HOST = 'panel.host.test';

    private const REFUSAL = 'panel.host.test is the panel\'s own address on this server, so no project can use it.';

    private ScriptedBroker $broker;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_PROXY_CA_HOST' => 'panel']);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $this->makeMainDomain($this->makeUser('panel', ['template' => 'dind', 'UID' => 1000, 'GID' => 1000], self::PANEL_HOST), self::PANEL_HOST);
        $this->shop = $this->makeMainDomain($this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test'), 'shop.test');
        $this->makeMainDomain($this->makeUser('bob', ['template' => 'dind', 'UID' => 1002, 'GID' => 1002], 'blog.test'), 'blog.test');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_the_panels_address_is_refused_as_a_new_domain_naming_it(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => self::PANEL_HOST, 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'domain')
            ->assertJsonPath('problems.0.code', 'panel_address')
            ->assertJsonPath('errors.domain.0', self::REFUSAL);

        $this->assertSame(1, Domain::query()->where('domain', self::PANEL_HOST)->count());
    }

    public function test_the_panels_address_is_refused_as_an_alias_naming_it(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [self::PANEL_HOST]])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'aliases')
            ->assertJsonPath('problems.0.code', 'panel_address')
            ->assertJsonPath('errors.aliases.0', self::REFUSAL);

        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    public function test_another_customers_domain_is_still_refused_as_one_that_exists(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Domain already exists.');

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['blog.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Domain alias blog.test is not available');
    }

    public function test_without_a_panel_project_the_name_is_refused_as_one_that_exists(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => false]);

        $this->postJson('/api/projects/alice/domains', ['domain' => self::PANEL_HOST, 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Domain already exists.');
    }
}
