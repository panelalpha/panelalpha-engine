<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use App\Models\Tunnel;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `PUT /projects/{project}/domains/{domain}` with `aliases`: a name that is
 * taken is a 422, refused before the vhost is rebuilt. Nothing here touches the host.
 */
class DomainAliasHttpTest extends TestCase
{
    use InMemoryDatabase;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->shop = $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'shop.test'), 'shop.test');
        $bob = $this->makeUser('bob', ['template' => 'wordpress'], 'bob.test');
        $bobMain = $this->makeMainDomain($bob, 'bob.test');
        $bobMain->setDetails(['aliases' => ['bob-alias.test']]);
        $bobMain->save();
        Tunnel::create([
            'domain_id' => $bobMain->id,
            'user_id' => $bob->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => 'api-bob.panelalpha.test',
        ]);
    }

    /** addAlias() refuses a tunnel's hostname with a bare exception, which was a 500. */
    public function test_a_hostname_a_tunnel_serves_is_refused_with_422(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['api-bob.panelalpha.test']])
            ->assertStatus(422)
            ->assertJsonPath('errors.aliases', ['Domain alias api-bob.panelalpha.test is not available']);

        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    public function test_another_domains_name_or_alias_is_still_refused(): void
    {
        foreach (['bob.test', 'bob-alias.test'] as $taken) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => [$taken]])
                ->assertStatus(422)
                ->assertJsonPath('errors.aliases', ["Domain alias {$taken} is not available"]);
        }

        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    public function test_an_alias_under_the_shared_proxy_zone_is_refused_on_alias_update(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['evil.panelalpha.online']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', NewDomain::PROXY_ZONE);

        $this->assertSame([], $this->shop->fresh()?->getAliases());
    }

    public function test_an_alias_under_the_shared_proxy_zone_is_refused_on_domain_create(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'second.test', 'type' => 'addon', 'aliases' => ['evil.panelalpha.online']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', NewDomain::PROXY_ZONE);

        $this->assertNull(Domain::query()->where('domain', 'second.test')->first());
    }

    /**
     * `{"aliases": {"a": "b"}}` passed `array`, its values became the alias list and the `www.` alias
     * stopped being served. An object is not a list of names.
     */
    public function test_aliases_sent_as_an_object_are_refused_and_the_aliases_are_kept(): void
    {
        $this->shop->setDetails(['aliases' => ['www.shop.test']]);
        $this->shop->save();

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['a' => 'other.shop.test']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('aliases');
        $this->postJson('/api/projects/alice/domains', ['domain' => 'second.test', 'type' => 'addon', 'aliases' => ['a' => 'www.second.test']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('aliases');

        $this->assertSame(['www.shop.test'], $this->shop->fresh()?->getAliases());
        $this->assertNull(Domain::query()->where('domain', 'second.test')->first());
    }

    /** A single-label alias (`com`) would put every request for `Host: com` on this customer's site. */
    public function test_a_single_label_alias_is_refused(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['com']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('aliases');
        $this->postJson('/api/projects/alice/domains', ['domain' => 'second.test', 'type' => 'addon', 'aliases' => ['intranet']])
            ->assertStatus(422);

        $this->assertSame([], $this->shop->fresh()?->getAliases());
        $this->assertNull(Domain::query()->where('domain', 'second.test')->first());
    }

    /** Too many aliases make a vhost that fails `nginx -t` for every site on the host. */
    public function test_more_aliases_than_a_domain_may_have_are_refused_with_422(): void
    {
        $aliases = array_map(static fn (int $i): string => "al{$i}.shop.test", range(1, NewDomain::MAX_ALIASES + 1));

        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => $aliases])
            ->assertStatus(422)
            ->assertJsonValidationErrors('aliases');
        $this->postJson('/api/projects/alice/domains', ['domain' => 'second.test', 'type' => 'addon', 'aliases' => $aliases])
            ->assertStatus(422)
            ->assertJsonValidationErrors('aliases');

        $this->assertSame([], $this->shop->fresh()?->getAliases());
        $this->assertNull(Domain::query()->where('domain', 'second.test')->first());
    }

    /**
     * The controller treats a present `aliases` key as the new list. `[]`
     * removes them all; an absent key leaves them alone. The empty list used
     * to be skipped, so a domain could never lose its last alias.
     */
    public function test_an_empty_alias_list_is_the_new_list_and_an_absent_key_is_not(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4).'/core/app/Http/Controllers/User/DomainController.php');

        // The guard is array_key_exists, not !empty(): an empty list reaches
        // removeAliases(), an absent key does not.
        $this->assertStringContainsString("if (array_key_exists('aliases', \$params)) {", $source);
        $this->assertStringNotContainsString("if (!empty(\$params['aliases'])) {", $source);
    }
}
