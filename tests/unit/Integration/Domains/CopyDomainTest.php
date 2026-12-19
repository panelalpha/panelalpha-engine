<?php

namespace Tests\Integration\Domains;

use App\Lib\Domains\CopyDomain;
use App\Lib\Domains\DomainAllocator;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeDomainAllocator;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A staging copy or clone of a project on a free panelalpha.online name gets
 * a name of its own one label deep, never `staging.<label>`, which the
 * proxy's certificate does not cover. That name is bought only once the copy
 * is being created.
 */
class CopyDomainTest extends TestCase
{
    use InMemoryDatabase;

    private FakeDomainAllocator $allocator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->allocator = new FakeDomainAllocator;
        $this->app->instance(DomainAllocator::class, $this->allocator);
        Setting::setRuntimeSettings(['license_key' => 'K']);
        config(['connect.url' => 'https://connect.panelalpha.com']);
        Http::fake(['connect.panelalpha.com/*' => Http::response(null, 204)]);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_staging_copy_of_an_own_domain_is_named_staging_in_front_of_it(): void
    {
        $copy = CopyDomain::forStaging('shop.example.com', null);

        $this->assertSame('staging.shop.example.com', $copy?->claim('shopcopy'));
        $this->assertSame([], $this->allocator->asked);
    }

    public function test_a_clone_of_an_own_domain_is_named_clone_in_front_of_it(): void
    {
        $copy = CopyDomain::forClone('shop.example.com', null);

        $this->assertSame('clone.shop.example.com', $copy?->claim('shopcopy'));
        $this->assertSame([], $this->allocator->asked);
    }

    public function test_a_clone_leaves_the_address_its_sources_staging_copy_is_planned(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop.example.com');
        $this->makeMainDomain($live, 'shop.example.com');

        $clone = $live->makeClone('shopcopy', CopyDomain::forClone($live->domain, null));
        $staging = CopyDomain::forStaging($live->domain, null);

        $this->assertSame('clone.shop.example.com', $clone->domain);
        $this->assertNull($staging?->refusal('shopstage', $live));
        $this->assertSame('staging.shop.example.com', $staging?->claim('shopstage'));
    }

    public function test_a_clone_name_already_taken_gets_a_suffixed_one(): void
    {
        $taken = $this->makeUser('other', ['template' => 'dind'], 'clone.shop.example.com');
        $this->makeMainDomain($taken, 'clone.shop.example.com');

        $this->assertMatchesRegularExpression(
            '/^clone\d{4}\.shop\.example\.com$/',
            (string) CopyDomain::forClone('shop.example.com', null)?->claim('shopcopy'),
        );
    }

    public function test_a_requested_name_loses_its_www(): void
    {
        $this->assertSame('copy.example.com', CopyDomain::forStaging('shop-565d.panelalpha.online', 'www.copy.example.com')?->claim('shopcopy'));
        $this->assertSame('copy.example.com', CopyDomain::forClone('shop-565d.panelalpha.online', 'www.copy.example.com')?->claim('shopcopy'));
        $this->assertSame([], $this->allocator->asked);
    }

    public function test_a_copy_of_a_panelalpha_online_name_buys_one_of_its_own_only_when_claimed(): void
    {
        $copy = CopyDomain::forStaging('shop-565d.panelalpha.online', null);

        $this->assertNotNull($copy);
        $this->assertNull($copy->refusal('shop1234', $this->source()));
        $this->assertSame([], $this->allocator->asked);
        $this->assertSame('shop1234-9f0e.panelalpha.online', $copy->claim('shop1234'));
        $this->assertSame(['shop1234'], $this->allocator->asked);
    }

    public function test_a_requested_name_already_on_the_engine_is_refused(): void
    {
        $this->makeMainDomain($this->makeUser('shop', ['template' => 'dind'], 'shop.example.com'), 'shop.example.com');

        $this->assertSame(
            ['code' => 'domain_taken', 'message' => 'Domain already exists.'],
            CopyDomain::forClone('live.example.com', 'www.shop.example.com')?->refusal('shopcopy', $this->source()),
        );
    }

    public function test_the_servers_own_name_needs_the_copys_host_domain_permission(): void
    {
        Setting::setRuntimeSettings(['license_key' => 'K', PublicRoutingGrants::SETTING => '', 'cert_domain' => 'host.example.test']);
        $copy = CopyDomain::forClone('shop.example.com', 'www.host.example.test');
        $this->assertNotNull($copy);

        $this->assertSame(HostDomain::CLAIM_REFUSED, $copy->refusal('shopcopy', $this->source())['code'] ?? null);
        $this->assertSame(HostDomain::claimRefusal('shopcopy', 'host.example.test'), $copy->refusal('shopcopy', $this->source()));

        (new PublicRoutingGrants)->allow('shop', [PublicRoutingGrants::HOST_DOMAIN]);
        $this->assertNotNull($copy->refusal('shopcopy', $this->source()), 'the source\'s permission is not the copy\'s');

        (new PublicRoutingGrants)->allow('shopcopy', [PublicRoutingGrants::HOST_DOMAIN]);
        $this->assertNull($copy->refusal('shopcopy', $this->source()));
    }

    /** The project a copy is made from, unsaved: it holds no name, so the copy's zone is nobody's. */
    private function source(): User
    {
        return User::make(['username' => 'shop', 'domain' => 'shop.example.com', 'details' => []]);
    }

    public function test_the_copy_records_where_its_name_came_from_and_the_proxy_registration(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop-565d.panelalpha.online');

        $dest = $live->makePendingStaging('shop1234', CopyDomain::forStaging($live->domain, null));

        $this->assertSame('shop1234-9f0e.panelalpha.online', $dest->domain);
        $this->assertSame('panelalpha_online', $dest->refresh()->getDetails()['domain']['source'] ?? null);
        $this->assertSame('proxy', $dest->getDetails()['domain']['tls_terminated_at'] ?? null);
        $domain = Domain::query()->where('domain', 'shop1234-9f0e.panelalpha.online')->sole();
        $this->assertSame([], $domain->getAliases());
        $tunnel = Tunnel::query()->where('user_id', $dest->id)->sole();
        $this->assertSame('shop1234-9f0e.panelalpha.online', $tunnel->hostname);
        $this->assertSame(Tunnel::PROVIDER_PANELALPHA, $tunnel->provider);
        $this->assertSame($domain->id, $tunnel->domain_id);
        Http::assertNothingSent();
    }

    public function test_a_copy_that_cannot_be_saved_gives_its_bought_name_back(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop-565d.panelalpha.online');
        $this->makeUser('shop1234', [], 'taken.example.com');

        try {
            $live->makePendingStaging('shop1234', CopyDomain::forStaging($live->domain, null));
            $this->fail('Expected the copy to collide with the existing account.');
        } catch (UniqueConstraintViolationException) {
        }

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === 'https://connect.panelalpha.com/api/without-dns/sites/shop1234-9f0e.panelalpha.online');
        $this->assertSame(0, Tunnel::query()->count());
    }

    public function test_a_failed_copy_of_an_own_domain_has_nothing_to_give_back(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop.example.com');
        $this->makeUser('shopcopy', [], 'taken.example.com');

        try {
            $live->makeClone('shopcopy', CopyDomain::forClone($live->domain, null));
            $this->fail('Expected the clone to collide with the existing account.');
        } catch (UniqueConstraintViolationException) {
        }

        Http::assertNothingSent();
    }

    public function test_a_clone_of_an_own_domain_records_nothing(): void
    {
        $live = $this->makeUser('shop', ['template' => 'dind'], 'shop.example.com');

        $clone = $live->makeClone('shopcopy', CopyDomain::forClone($live->domain, null));

        $this->assertSame('clone.shop.example.com', $clone->domain);
        $this->assertArrayNotHasKey('domain', $clone->refresh()->getDetails());
        $this->assertSame(['www.clone.shop.example.com'], Domain::query()->where('user_id', $clone->id)->sole()->getAliases());
        $this->assertSame(0, Tunnel::query()->count());
        $this->assertSame([], $this->allocator->asked);
    }

    /**
     * A source near the limit has a copy name past it: the clone or staging copy was made under that name, failed on
     * its vhost file, and could be neither rolled back nor deleted.
     */
    public function test_a_generated_copy_name_longer_than_a_domain_may_be_is_refused(): void
    {
        // 225 characters: a domain the engine takes, whose `clone.` (231) and `staging.` (233) names it does not.
        $source = str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 28).'.test';
        $this->assertSame(225, strlen($source));

        foreach ([CopyDomain::forClone($source, null), CopyDomain::forStaging($source, null)] as $copy) {
            $this->assertNotNull($copy);
            $this->assertSame('domain_too_long', $copy->refusal('shopcopy', $this->source())['code'] ?? null);
        }
        $this->assertNull(CopyDomain::forClone('shop.example.com', null)?->refusal('shopcopy', $this->source()));
    }
}
