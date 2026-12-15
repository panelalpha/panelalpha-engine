<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Setting;
use App\Models\Tunnel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * POST /projects/{project}/domains/{domain}/tunnels with a panelalpha.online hostname: labels are first come, first
 * served, so a domain may take its own label and siblings of it only, never another project's name. The Connect
 * endpoint is faked; a sibling it accepts would rebuild the vhost, so siblings are checked against a proxy that
 * refuses the name, which proves the request got past the label check.
 */
class TunnelLabelHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['license_key' => 'K', 'default_ipv4' => TestNetwork::public(10)]);
        config(['connect.url' => 'https://connect.panelalpha.com']);

        $this->makeMainDomain($this->makeUser('shop', [], 'shop.panelalpha.online'), 'shop.panelalpha.online');
        $this->makeMainDomain($this->makeUser('acme', [], 'acme.example.com'), 'acme.example.com');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_another_projects_label_is_refused_before_the_proxy_is_asked(): void
    {
        Http::fake();

        foreach (['other.panelalpha.online', 'shopx.panelalpha.online', 'shop-api.panelalpha.online', '-shop.panelalpha.online'] as $hostname) {
            $this->postJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels', ['provider' => 'panelalpha', 'hostname' => $hostname])
                ->assertStatus(422)
                ->assertJsonValidationErrors('hostname');
        }
        $this->postJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels', ['hostname' => 'other.panelalpha.online'])
            ->assertStatus(422)
            ->assertJsonPath('errors.hostname.0', 'other.panelalpha.online is not a name of shop.panelalpha.online: use shop.panelalpha.online '
                .'or a sibling of it such as api-shop.panelalpha.online, or omit hostname to get a preview name.');

        Http::assertNothingSent();
        $this->assertSame(0, Tunnel::query()->count());
    }

    public function test_a_domain_outside_panelalpha_online_is_refused_a_label_that_is_not_its_own(): void
    {
        Http::fake();

        $this->postJson('/api/projects/acme/domains/acme.example.com/tunnels', ['hostname' => 'shop.panelalpha.online'])
            ->assertStatus(422)
            ->assertJsonPath('errors.hostname.0', 'shop.panelalpha.online is not a name of acme.example.com: use acme-example-com.panelalpha.online '
                .'or a sibling of it such as api-acme-example-com.panelalpha.online, or omit hostname to get a preview name.');

        Http::assertNothingSent();
    }

    public function test_the_domains_own_label_is_accepted(): void
    {
        Http::fake([
            'connect.panelalpha.com/api/without-dns/sites' => Http::response([
                'status' => 'success',
                'data' => ['valid_until' => null, 'model' => ['id' => 7]],
            ], 200),
        ]);

        $this->postJson('/api/projects/shop/domains/shop.panelalpha.online/tunnels', ['hostname' => 'shop.panelalpha.online'])
            ->assertStatus(201)
            ->assertJsonPath('data.hostname', 'shop.panelalpha.online');
    }

    public function test_siblings_of_the_domains_label_reach_the_proxy(): void
    {
        Http::fake(['*' => Http::response(['status' => 'error', 'message' => 'Site already exists. Use PUT to update.'], 409)]);

        foreach ([
            ['shop', 'shop.panelalpha.online', 'api-shop.panelalpha.online', 'api-shop'],
            ['acme', 'acme.example.com', 'acme-example-com.panelalpha.online', 'acme-example-com'],
            ['acme', 'acme.example.com', 'ws-acme-example-com.panelalpha.online', 'ws-acme-example-com'],
        ] as [$project, $domain, $hostname, $path]) {
            $this->postJson("/api/projects/{$project}/domains/{$domain}/tunnels", ['hostname' => $hostname])
                ->assertStatus(422)
                ->assertJsonMissingPath('errors.hostname.1');
            Http::assertSent(static fn (Request $request): bool => ($request->data()['path'] ?? null) === $path);
        }
        $this->assertSame(0, Tunnel::query()->count());
    }
}
