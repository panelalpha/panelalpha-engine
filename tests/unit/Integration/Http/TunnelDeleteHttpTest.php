<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use Illuminate\Support\Facades\Http;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * DELETE and POST /projects/{project}/domains/{domain}/tunnels on the PanelAlpha Online name a domain is itself called
 * by. The Connect endpoint is faked; the tunnel is the domain's own name, so no sibling vhost is rebuilt.
 */
class TunnelDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;

    private Domain $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['license_key' => 'K', 'default_ipv4' => TestNetwork::public(10)]);
        config(['connect.url' => 'https://connect.panelalpha.com']);
        Http::fake(['connect.panelalpha.com/*' => Http::response(['status' => 'success'], 200)]);

        $this->shop = $this->makeMainDomain(
            $this->makeUser('shop', [], 'shop.panelalpha.online'),
            'shop.panelalpha.online'
        );
        Tunnel::create([
            'domain_id' => $this->shop->id,
            'user_id' => $this->shop->user_id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => 'shop.panelalpha.online',
            'details' => ['purpose' => Tunnel::PURPOSE_DEFAULT, 'path' => 'shop'],
        ]);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /** It is the address the site answers on: one unconfirmed call took the site off the internet. */
    public function test_the_name_the_domain_is_called_by_is_not_removed_without_confirm(): void
    {
        $response = $this->deleteJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels/shop.panelalpha.online');

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.code', 'confirm_required');
        $this->assertNotNull(Tunnel::findByHostname('shop.panelalpha.online'));
        Http::assertNothingSent();
    }

    public function test_the_name_the_domain_is_called_by_is_removed_with_confirm(): void
    {
        $response = $this->deleteJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels/shop.panelalpha.online?confirm=1');

        $response->assertStatus(200);
        $this->assertNull(Tunnel::findByHostname('shop.panelalpha.online'));
    }

    public function test_confirm_in_the_body_is_taken_too(): void
    {
        $this->deleteJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels/shop.panelalpha.online', ['confirm' => true])
            ->assertStatus(200);
    }

    public function test_a_label_longer_than_63_characters_is_a_422_before_anything_is_registered(): void
    {
        $response = $this->postJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels', [
            'hostname' => str_repeat('a', 64),
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('hostname');
        $this->assertSame(1, Tunnel::query()->count());
        Http::assertNothingSent();
    }
}
