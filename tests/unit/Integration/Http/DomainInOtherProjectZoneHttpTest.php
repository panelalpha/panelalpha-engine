<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProblemException;
use App\Http\Middleware\Authenticate;
use App\Lib\Domains\NewDomain;
use App\Lib\Project\ProjectCreator;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use Mockery;
use ReflectionMethod;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * An addon, an alias, a new project's main domain and Change Domain refuse a name below or above a domain another
 * project holds, before anything reaches the host.
 */
class DomainInOtherProjectZoneHttpTest extends TestCase
{
    use InMemoryDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings(['cert_domain' => '', 'default_ipv4' => TestNetwork::public(7)]);
        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('exec', 'runProcess', 'runProcessOnHost', 'runProcessWithCallbacks')
            ->andThrow(new \RuntimeException('a refused domain reaches nothing on the host'));
        $this->app->instance(System::class, $system);

        $this->alice = $this->makeUser('alice', ['template' => 'wordpress'], 'shop.test');
        $shop = $this->makeMainDomain($this->alice, 'shop.test');
        $shop->setDetails(['aliases' => ['shop-alias.test']]);
        $shop->save();
        $this->bob = $this->makeUser('bob', ['template' => 'wordpress'], 'bob.test');
        $this->makeMainDomain($this->bob, 'bob.test');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_addon_below_another_projects_domain_or_alias_is_refused(): void
    {
        foreach (['probe.shop.test', 'deep.sub.shop.test', 'x.shop-alias.test', 'www.probe.shop.test'] as $name) {
            $response = $this->postJson('/api/projects/bob/domains', ['domain' => $name, 'type' => 'addon']);

            $response->assertStatus(422);
            $response->assertJsonPath('problems.0.field', 'domain');
            $response->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        }
        $this->assertSame(['bob.test'], $this->namesOf($this->bob));
    }

    public function test_an_alias_below_another_projects_domain_is_refused_on_a_new_addon(): void
    {
        $response = $this->postJson('/api/projects/bob/domains', [
            'domain' => 'bob-two.test',
            'type' => 'addon',
            'aliases' => ['evil.deep.shop.test'],
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'aliases');
        $response->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        $this->assertSame(['bob.test'], $this->namesOf($this->bob));
    }

    public function test_an_alias_below_another_projects_domain_is_refused_on_an_existing_domain(): void
    {
        foreach (['probe.shop.test', 'x.shop-alias.test'] as $name) {
            $response = $this->putJson('/api/projects/bob/domains/bob.test', ['aliases' => [$name]]);

            $response->assertStatus(422);
            $response->assertJsonPath('problems.0.field', 'aliases');
            $response->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        }
        $this->assertSame([], Domain::query()->where('domain', 'bob.test')->firstOrFail()->getAliases());
    }

    /** The refusal names the zone the caller wrote, and never the project that holds it. */
    public function test_the_refusal_does_not_name_the_other_project(): void
    {
        $message = (string) $this->postJson('/api/projects/bob/domains', ['domain' => 'probe.shop.test', 'type' => 'addon'])
            ->json('message');

        $this->assertStringContainsString('shop.test', $message);
        $this->assertStringNotContainsString('alice', $message);
    }

    public function test_names_below_a_projects_own_domains_and_free_names_stay_open(): void
    {
        $this->assertNull(NewDomain::zoneProblem($this->alice, 'deep.sub.shop.test', ['x.shop-alias.test']));
        $this->assertNull(NewDomain::zoneProblem($this->bob, 'shop-other.test', ['www.bob.test', 'a.b.free.test']));
        $this->assertNull(NewDomain::zoneProblem($this->bob, null, []));
    }

    /** The nearest name above decides: a project's own domain inside another project's zone keeps its own names. */
    public function test_a_projects_own_domain_inside_another_zone_keeps_its_names(): void
    {
        $carol = $this->makeUser('carol', ['template' => 'wordpress'], 'blog.shop.test');
        $this->makeMainDomain($carol, 'blog.shop.test');

        $this->assertNull(NewDomain::zoneProblem($carol, 'www.blog.shop.test', ['x.y.blog.shop.test']));
        $this->assertSame(NewDomain::IN_OTHER_PROJECT, NewDomain::zoneProblem($carol, 'news.shop.test', [])['code'] ?? null);
    }

    /** A staging copy and its live project are one owner: each may use names below the other's domains. */
    public function test_a_live_project_and_its_staging_copies_count_as_one_owner(): void
    {
        $staging = $this->makeUser('alicestg', ['template' => 'wordpress'], 'staging.shop-stage.test');
        $staging->staging = $this->alice->id;
        $staging->save();
        $this->makeMainDomain($staging, 'staging.shop-stage.test');

        $this->assertNull(NewDomain::zoneProblem($staging->refresh(), 'preview.shop.test', []));
        $this->assertNull(NewDomain::zoneProblem($this->alice, 'x.staging.shop-stage.test', []));
        $this->assertNotNull(NewDomain::zoneProblem($this->bob, 'x.staging.shop-stage.test', []));
    }

    /** Only an addon or an alias was checked: a new project's main domain could still sit in another project's zone. */
    public function test_a_new_projects_main_domain_below_another_projects_domain_is_refused(): void
    {
        $this->app->make(System::class)->shouldReceive('isUidExists')->andReturn(false);
        $check = new ReflectionMethod(ProjectCreator::class, 'assertNameStillFree');

        foreach (['z.shop.test', 'x.shop-alias.test'] as $name) {
            $newcomer = User::make(['username' => 'newcomer', 'domain' => $name, 'details' => []]);
            $problem = null;
            try {
                $check->invoke(null, $newcomer, $name, 'name');
            } catch (ProblemException $e) {
                $problem = $e->problems[0];
            }

            $this->assertSame('domain', $problem['field'] ?? null, $name);
            $this->assertSame(NewDomain::IN_OTHER_PROJECT, $problem['code'] ?? null, $name);
        }
    }

    /**
     * Change Domain checked exact names only: a project's main domain could be renamed into another project's zone, and
     * the rename could not be undone, since its old generated name is then refused.
     */
    public function test_renaming_a_main_domain_into_another_projects_zone_is_refused(): void
    {
        foreach (['w.shop.test', 'x.shop-alias.test'] as $name) {
            $this->putJson('/api/projects/bob', ['domain' => $name])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'domain')
                ->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        }
        $this->assertSame(['bob.test'], $this->namesOf($this->bob));
    }

    /**
     * The zone rule walked upward only: a project could take the parent of a name another project held, which left that
     * project's live name inside a zone it did not own.
     */
    public function test_a_name_above_another_projects_domain_or_alias_is_refused(): void
    {
        $carol = $this->makeUser('carol', ['template' => 'wordpress'], 'blog.zone.test');
        $blog = $this->makeMainDomain($carol, 'blog.zone.test');
        $blog->setDetails(['aliases' => ['img.cdn-zone.test']]);
        $blog->save();

        $this->postJson('/api/projects/bob/domains', ['domain' => 'zone.test', 'type' => 'addon'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'domain')
            ->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        $this->assertSame(NewDomain::IN_OTHER_PROJECT, NewDomain::zoneProblem($this->bob, null, ['cdn-zone.test'])['code'] ?? null);
        $this->assertNull(NewDomain::zoneProblem($carol, 'zone.test', ['cdn-zone.test']));
        $this->assertSame(['bob.test'], $this->namesOf($this->bob));
    }

    /**
     * An install with its own domain gives the panel project that name and makes it the engine's name too, which is the
     * base new projects are named under: the panel holding it closed the zone to every name the engine itself offered.
     */
    public function test_names_under_the_engine_name_the_panel_holds_stay_open_and_the_name_itself_does_not(): void
    {
        $this->panelOnEngineName('panel-host.test');
        $this->app->make(System::class)->shouldReceive('isUidExists')->andReturn(false);
        $check = new ReflectionMethod(ProjectCreator::class, 'assertNameStillFree');

        $this->assertNull(NewDomain::zoneProblem($this->bob, 'x.panel-host.test', ['y.panel-host.test']));
        $newcomer = User::make(['username' => 'newcomer', 'domain' => 'newcomer.panel-host.test', 'details' => []]);
        $check->invoke(null, $newcomer, 'newcomer.panel-host.test', 'name');

        $this->postJson('/api/projects/bob/domains', ['domain' => 'panel-host.test', 'type' => 'addon'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'domain');
        $problem = null;
        try {
            $check->invoke(null, User::make(['username' => 'other', 'domain' => 'panel-host.test', 'details' => []]), 'panel-host.test', 'name');
        } catch (ProblemException $e) {
            $problem = $e->problems[0];
        }
        $this->assertSame('domain', $problem['field'] ?? null);
        $this->assertSame(['bob.test'], $this->namesOf($this->bob));
    }

    /** Only the engine's own name opens: the panel's other names, and that name held by any other project, keep their zones. */
    public function test_other_panel_names_and_the_engine_name_held_by_another_project_keep_their_zones(): void
    {
        $this->panelOnEngineName('panel-host.test');
        $this->assertSame(NewDomain::IN_OTHER_PROJECT, NewDomain::zoneProblem($this->bob, 'x.www.panel-host.test', [])['code'] ?? null);

        Setting::setRuntimeSettings(['cert_domain' => 'shop.test', 'default_ipv4' => TestNetwork::public(7)]);
        $this->assertSame(NewDomain::IN_OTHER_PROJECT, NewDomain::zoneProblem($this->bob, 'x.shop.test', [])['code'] ?? null);
        $this->assertSame(NewDomain::IN_OTHER_PROJECT, NewDomain::zoneProblem($this->bob, 'x.panel-host.test', [])['code'] ?? null);
    }

    /** The panel project holding $name, with its `www.` alias, as the engine's own name. */
    private function panelOnEngineName(string $name): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => 1, 'env.APP_LITE_PROXY_CA_HOST' => 'panel']);
        Setting::setRuntimeSettings(['cert_domain' => $name, 'default_ipv4' => TestNetwork::public(7)]);
        $panel = $this->makeUser('panel', ['template' => 'panel'], $name);
        $main = $this->makeMainDomain($panel, $name);
        $main->setDetails(['aliases' => ['www.'.$name]]);
        $main->save();
    }

    /** @return list<string> */
    private function namesOf(User $user): array
    {
        return Domain::query()->where('user_id', $user->id)->orderBy('domain')->pluck('domain')->all();
    }
}
