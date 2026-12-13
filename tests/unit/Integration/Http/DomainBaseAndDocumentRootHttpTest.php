<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Two names and one setting a project's domain may not take: the zone the engine names projects under, and a document
 * root on a domain that proxies to its app. Each is a 422 before the host is touched.
 */
class DomainBaseAndDocumentRootHttpTest extends TestCase
{
    use InMemoryDatabase;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['cert_domain' => '', 'default_ipv4' => TestNetwork::public(7), 'default_wildcard_domain' => 'Sites.Example.NET']);

        $this->shop = $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'shop.test'), 'shop.test');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /**
     * A client added the host's sites base as an addon: the base served that client's site, and every other client was
     * refused every `<name>.<base>`, so no new project could be created on the host under its default name.
     */
    public function test_the_sites_base_domain_is_refused_as_a_new_domain_and_as_an_alias(): void
    {
        foreach (['sites.example.net', 'SITES.example.net'] as $name) {
            $this->postJson('/api/projects/alice/domains', ['domain' => $name, 'type' => 'addon'])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'domain')
                ->assertJsonPath('problems.0.code', 'sites_base_domain');
        }
        foreach (['panelalpha.online', 'panelalpha.direct'] as $name) {
            $this->postJson('/api/projects/alice/domains', ['domain' => $name, 'type' => 'addon'])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.code', 'sites_base_domain');
        }

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['sites.example.net']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'aliases')
            ->assertJsonPath('problems.0.code', 'sites_base_domain');

        $this->assertNull(Domain::query()->where('domain', 'sites.example.net')->first());
        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    public function test_a_base_written_as_a_wildcard_is_refused_too(): void
    {
        Setting::setRuntimeSettings(['cert_domain' => '', 'default_ipv4' => TestNetwork::public(7), 'default_wildcard_domain' => '*.wild.example.net']);

        $this->postJson('/api/projects/alice/domains', ['domain' => 'wild.example.net', 'type' => 'addon'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'sites_base_domain');
    }

    /** The vhost proxies every request to the app, so a document root there would do nothing. */
    public function test_a_new_document_root_on_a_domain_that_proxies_to_its_app_is_refused(): void
    {
        ProxyRule::query()->create([
            'owner_scope' => 'user', 'username' => 'alice', 'enabled' => true, 'transport' => 'http',
            'listen_ip' => '*', 'listen_port' => 80, 'server_name' => 'shop.test',
            'upstream_host' => 'alice', 'upstream_port' => 8080, 'upstream_protocol' => 'http', 'is_generated' => false,
        ]);

        $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => '/marker/public_html'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'document_root')
            ->assertJsonPath('problems.0.code', 'document_root_unused');

        $this->assertSame('/shop.test/public_html', $this->shop->fresh()?->getDocumentRoot());
    }
}
