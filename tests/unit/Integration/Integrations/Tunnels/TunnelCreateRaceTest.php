<?php

namespace Tests\Integration\Integrations\Tunnels;

use App\Integrations\Tunnels\TunnelManager;
use App\Lib\Apis\PanelAlpha\PanelAlphaException;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Parallel creates of one panelalpha.online name were each stored under whatever suffixed name the proxy
 * invented for them, so one request made several public hostnames.
 */
class TunnelCreateRaceTest extends TestCase
{
    use InMemoryDatabase;

    private User $alice;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->alice = $this->makeUser('alice');
        $this->domain = $this->makeMainDomain($this->alice, 'alice.test');
        Setting::setRuntimeSettings(['license_key' => 'TEST-KEY', 'default_ipv4' => TestNetwork::public(6)]);
        config(['connect.url' => 'https://connect.panelalpha.com']);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_name_the_proxy_registered_instead_of_the_requested_one_is_not_kept(): void
    {
        Http::fake([
            'connect.panelalpha.com/api/without-dns/sites' => Http::response([
                'status' => 'success',
                'data' => ['path' => 'par-alice1.panelalpha.online', 'model' => ['id' => 7]],
            ], 200),
            'connect.panelalpha.com/api/without-dns/sites/*' => Http::response(null, 204),
        ]);

        try {
            TunnelManager::createTunnel($this->alice, $this->domain, 'par-alice.panelalpha.online', Tunnel::PROVIDER_PANELALPHA);
            $this->fail('A tunnel was stored under a name nobody asked for.');
        } catch (PanelAlphaException $e) {
            $this->assertSame("Hostname 'par-alice.panelalpha.online' is already in use.", $e->getMessage());
        }

        $this->assertSame(0, Tunnel::query()->count());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/without-dns/sites/par-alice1.panelalpha.online'));
    }

    public function test_the_requested_name_is_stored_when_the_proxy_registers_it(): void
    {
        Http::fake([
            'connect.panelalpha.com/api/without-dns/sites' => Http::response([
                'status' => 'success',
                'data' => ['path' => 'bob-shop.panelalpha.online', 'model' => ['id' => 7]],
            ], 200),
        ]);
        $bob = $this->makeUser('bob');
        $ownName = $this->makeMainDomain($bob, 'bob-shop.panelalpha.online');

        $tunnel = TunnelManager::createTunnel($bob, $ownName, 'Bob-Shop.panelalpha.online', Tunnel::PROVIDER_PANELALPHA);

        $this->assertSame('bob-shop.panelalpha.online', $tunnel->hostname);
        Http::assertSentCount(1);
    }
}
