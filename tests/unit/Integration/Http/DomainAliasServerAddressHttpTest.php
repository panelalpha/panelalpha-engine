<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Models\Domain;
use App\Models\Setting;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `PUT /projects/{project}/domains/{domain}` with `aliases` the server answers on itself, or written so the check for
 * a taken name misses it: a 422 before the vhost is rebuilt. Nothing here touches the host.
 */
class DomainAliasServerAddressHttpTest extends TestCase
{
    use InMemoryDatabase;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['cert_domain' => '', 'default_ipv4' => TestNetwork::public(7)]);

        $this->shop = $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'shop.test'), 'shop.test');
        $this->makeMainDomain($this->makeUser('bob', ['template' => 'wordpress'], 'bob.test'), 'bob.test');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /**
     * The panel's catch-all answers for the server's addresses and `localhost`, and a project's vhost listing
     * one as an alias served the project on the panel's own URL. The engine's address is also reached as
     * `<dotted IPv4>.panelalpha.direct`.
     */
    public function test_an_address_of_the_server_is_refused_as_an_alias(): void
    {
        foreach ([TestNetwork::public(7), TestNetwork::private(5), 'localhost', 'LocalHost', TestNetwork::public(7).'.panelalpha.direct', str_replace('.', '-', TestNetwork::public(7)).'.panelalpha.direct'] as $name) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [$name]])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'aliases');
        }
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [TestNetwork::public(7)]])
            ->assertJsonPath('problems.0.code', HostDomain::SERVER_ADDRESS);

        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    /** `bob.test.` is not `bob.test` to the check for a taken name, so a trailing dot is refused. */
    public function test_a_trailing_dot_is_refused(): void
    {
        foreach (['bob.test.', 'free-name.test.'] as $name) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [$name]])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.code', HostDomain::TRAILING_DOT);
        }

        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    /** `POST /projects/{project}/domains` refuses the dotted spelling as the domain itself. */
    public function test_the_dotted_spelling_of_the_engines_address_is_refused_as_a_new_domain(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => TestNetwork::public(7).'.panelalpha.direct', 'type' => 'addon'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', HostDomain::SERVER_ADDRESS);
    }
}
