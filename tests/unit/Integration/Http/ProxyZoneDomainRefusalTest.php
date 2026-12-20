<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Domains\CopyDomain;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A name under panelalpha.online is served only once PanelAlpha Online registers it, so a copy or an addon domain
 * given one by name is refused with `domain_proxy_zone`, as a main-domain rename is, before anything is made.
 */
class ProxyZoneDomainRefusalTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        Setting::setRuntimeSettings([PublicRoutingGrants::SETTING => '']);
        $source = $this->makeUser('source', ['template' => 'dind']);
        $this->makeMainDomain($source, 'source.example.test');
        LocalRoot::answerLocally();
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_named_under_panelalpha_online_is_refused(): void
    {
        $this->postJson('/api/projects/source/clone', ['new_username' => 'srccopy', 'domain' => 'evil.panelalpha.online'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'domain')
            ->assertJsonPath('problems.0.code', 'domain_proxy_zone');

        $this->assertNothingCreated();
    }

    public function test_a_staging_copy_named_under_panelalpha_online_is_refused(): void
    {
        $this->postJson('/api/projects/source/staging', ['new_username' => 'srcstage', 'domain' => 'www.evil.panelalpha.online'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'domain')
            ->assertJsonPath('problems.0.code', 'domain_proxy_zone');

        $this->assertNothingCreated();
    }

    public function test_an_addon_domain_under_panelalpha_online_is_refused(): void
    {
        foreach (['other.panelalpha.online', 'Deep.Other.PanelAlpha.Online', 'www.other.panelalpha.online'] as $name) {
            $this->postJson('/api/projects/source/domains', ['domain' => $name, 'type' => 'addon'])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'domain')
                ->assertJsonPath('problems.0.code', 'domain_proxy_zone');
        }

        $this->assertNothingCreated();
    }

    public function test_a_copy_only_refuses_a_requested_name_in_the_zone(): void
    {
        $source = User::findByUsernameOrFail('source');
        $this->assertSame('domain_proxy_zone', CopyDomain::forClone('source.example.test', 'evil.panelalpha.online')?->refusal('srccopy', $source)['code'] ?? null);
        $this->assertNull(CopyDomain::forClone('shop.panelalpha.online', null)?->refusal('srccopy', $source), 'an allocated name is not refused');
        $this->assertNull(CopyDomain::forClone('source.example.test', 'copy.example.test')?->refusal('srccopy', $source));
        $this->assertNull(CopyDomain::forClone('source.example.test', 'panelalpha.online.example.test')?->refusal('srccopy', $source));
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(['source'], User::query()->pluck('username')->all());
        $this->assertSame(['source.example.test'], Domain::query()->pluck('domain')->all());
    }
}
