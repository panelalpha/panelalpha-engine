<?php

namespace Tests\Integration\Integrations\Tunnels;

use App\Http\Middleware\Authenticate;
use App\Integrations\Tunnels\TunnelManager;
use App\Lib\Apis\PanelAlpha\PanelAlphaException;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\Tunnel;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * *.panelalpha.online labels are shared by every engine, so a project gets names built from its own and a few
 * siblings, and none at all while the proxy could not reach this engine. Checked before anything is registered.
 */
class TunnelProjectLabelsTest extends TestCase
{
    use InMemoryDatabase;

    private User $user;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['license_key' => 'K', 'default_ipv4' => TestNetwork::routable(10)]);
        config(['connect.url' => 'https://connect.panelalpha.com']);
        Http::fake();
        $this->user = $this->makeUser('shop');
        $this->domain = $this->makeMainDomain($this->user, 'shop.example.test');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_unrelated_label_is_refused(): void
    {
        foreach (['mail', 'squat1', 'other-project', 'shopping'] as $label) {
            $this->assertRefused($label, 'is not a name of this project');
        }

        $this->postJson('/api/projects/shop/domains/shop.example.test/tunnels', [
            'provider' => 'panelalpha',
            'hostname' => 'squat2.panelalpha.online',
        ])->assertStatus(422);
        Http::assertNothingSent();
        $this->assertSame(0, Tunnel::query()->count());
    }

    public function test_the_projects_names_and_their_siblings_are_accepted(): void
    {
        foreach (['shop', 'shop-example-test', 'api-shop', 's3-shop-example-test', 'shop-1a2b', 'preview-abcd1234'] as $label) {
            $this->assertSame(
                ["{$label}.panelalpha.online", Tunnel::PROVIDER_PANELALPHA],
                TunnelManager::assertCreatable($this->user, $this->domain, "{$label}.panelalpha.online", Tunnel::PROVIDER_PANELALPHA)
            );
        }
    }

    public function test_a_project_holds_a_few_siblings_at_most(): void
    {
        $this->tunnel('shop.panelalpha.online');
        $this->tunnel('preview-abcd1234.panelalpha.online');
        for ($i = 1; $i < TunnelManager::MAX_SIBLING_LABELS; $i++) {
            $this->tunnel("api{$i}-shop.panelalpha.online");
        }
        TunnelManager::assertCreatable($this->user, $this->domain, 'last-shop.panelalpha.online', Tunnel::PROVIDER_PANELALPHA);
        $this->tunnel('last-shop.panelalpha.online');

        $this->assertRefused('one-more-shop', 'This project already has '.TunnelManager::MAX_SIBLING_LABELS.' sibling');
        // Its own name and an allocated preview are not siblings.
        TunnelManager::assertCreatable($this->user, $this->domain, 'shop-example-test.panelalpha.online', Tunnel::PROVIDER_PANELALPHA);
        TunnelManager::assertCreatable($this->user, $this->domain, 'preview-wxyz9876.panelalpha.online', Tunnel::PROVIDER_PANELALPHA);
    }

    public function test_no_label_is_accepted_while_default_ipv4_is_private(): void
    {
        Setting::setRuntimeSettings(['license_key' => 'K', 'default_ipv4' => TestNetwork::private(21)]);

        foreach (['shop', 'preview-abcd1234'] as $label) {
            $this->assertRefused($label, 'default_ipv4 is '.TestNetwork::private(21).', an address the proxy cannot reach');
        }
    }

    private function assertRefused(string $label, string $reason): void
    {
        try {
            TunnelManager::assertCreatable($this->user, $this->domain, "{$label}.panelalpha.online", Tunnel::PROVIDER_PANELALPHA);
        } catch (PanelAlphaException $e) {
            $this->assertStringContainsString($reason, $e->getMessage(), $label);

            return;
        }
        $this->fail("{$label}.panelalpha.online was accepted");
    }

    private function tunnel(string $hostname): void
    {
        Tunnel::create([
            'domain_id' => $this->domain->id,
            'user_id' => $this->user->id,
            'provider' => Tunnel::PROVIDER_PANELALPHA,
            'hostname' => $hostname,
            'details' => [],
        ]);
    }
}
