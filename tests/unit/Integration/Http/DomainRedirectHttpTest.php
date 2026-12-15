<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\Models\Tunnel;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `PUT /projects/{project}/domains/{domain}` with `redirect_enabled` and no
 * URL: a 422 that says what to do, refused before the vhost is rebuilt.
 * Nothing here touches the host.
 */
class DomainRedirectHttpTest extends TestCase
{
    use InMemoryDatabase;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->shop = $this->makeMainDomain($this->makeUser('alice', ['template' => 'wordpress'], 'shop.test'), 'shop.test');
    }

    public function test_a_redirect_with_no_url_is_refused_with_a_sentence(): void
    {
        $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Enter the URL to redirect the domain to.')
            ->assertJsonPath('errors.redirect_url', ['Enter the URL to redirect the domain to.']);

        $this->assertFalse((bool) $this->shop->fresh()?->redirectEnabled());
    }

    public function test_the_empty_url_a_form_sends_is_the_same_refusal(): void
    {
        foreach (['', null] as $url) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => $url])
                ->assertStatus(422)
                ->assertJsonPath('errors.redirect_url', ['Enter the URL to redirect the domain to.']);
        }

        $this->assertNull($this->shop->fresh()?->getRedirectUrl());
    }

    public function test_a_redirect_to_the_domain_itself_or_its_alias_is_refused(): void
    {
        $this->shop->addAlias('www.shop.test');
        $this->shop->save();

        foreach (['https://shop.test/', 'http://SHOP.test/x', 'https://www.shop.test'] as $url) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => $url])
                ->assertStatus(422)
                ->assertJsonPath('errors.redirect_url.0', 'The domain cannot redirect to itself (shop.test or one of its aliases): every request would be redirected again.');
        }

        $this->assertFalse((bool) $this->shop->fresh()?->redirectEnabled());
        $this->assertNull($this->shop->fresh()?->getRedirectUrl());
    }

    /** A tunnel attached to the domain reaches the same vhost, so a redirect to it answers itself again. */
    public function test_a_redirect_to_a_tunnel_hostname_of_the_domain_is_refused(): void
    {
        Tunnel::create([
            'domain_id' => $this->shop->id,
            'user_id' => $this->shop->user_id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => 'shop-test.panelalpha.online',
            'details' => ['path' => 'shop-test'],
        ]);

        foreach (['https://shop-test.panelalpha.online/', 'http://SHOP-TEST.panelalpha.online/x'] as $url) {
            $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => $url])
                ->assertStatus(422)
                ->assertJsonPath('errors.redirect_url.0', 'shop-test.panelalpha.online is a tunnel hostname of shop.test and reaches the same site, so every request would be redirected again.');
        }

        $this->assertFalse((bool) $this->shop->fresh()?->redirectEnabled());
        $this->assertNull($this->shop->fresh()?->getRedirectUrl());
    }
}
