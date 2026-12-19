<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Domains\NewDomain;
use App\Lib\Domains\SitesBaseDomain;
use App\Lib\Project\ProjectCopier;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\CopiesNothing;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A clone or staging copy named inside another project's zone was made and served there, while an addon of the same
 * name was refused: the copy's domain is held to the zone rule and the sites base domain rule a new domain is, over
 * REST, a typed copy and the CLI alike.
 */
class CopyDomainZoneRefusalTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        // The copying itself is not what is tested: a clone the checks let through stops here.
        $this->app->instance(ProjectCopier::class, new class extends ProjectCopier
        {
            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                return [];
            }
        });
        $alice = $this->makeUser('alice', ['template' => 'dind'], 'a.test');
        $this->makeMainDomain($alice, 'a.test');
        $source = $this->makeUser('bob', ['template' => 'dind', 'mysql_prefix' => 'bob_'], 'bob.example.test');
        $this->makeMainDomain($source, 'bob.example.test');
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_below_another_projects_domain_is_refused(): void
    {
        $this->assertRefused($this->postJson('/api/projects/bob/clone', ['new_username' => 'bzc', 'domain' => 'x.a.test']), 'domain');
        $this->assertRefused($this->postJson('/api/projects/bob/clone', ['new_username' => 'bzc', 'domain' => 'www.x.a.test']), 'domain');
    }

    public function test_a_staging_copy_below_another_projects_domain_is_refused(): void
    {
        $this->assertRefused($this->postJson('/api/projects/bob/staging', ['new_username' => 'bzs', 'domain' => 'y.a.test']), 'domain');
    }

    public function test_a_typed_copy_below_another_projects_domain_is_refused(): void
    {
        $response = $this->postJson('/api/projects', [
            'name' => 'bzc',
            'domain' => ['name' => 'x.a.test'],
            'source' => ['type' => 'project', 'from' => 'bob'],
        ]);

        $this->assertRefused($response, 'domain.name');
    }

    public function test_a_copy_above_another_projects_domain_is_refused(): void
    {
        $carol = $this->makeUser('carol', ['template' => 'dind'], 'shop.zone.test');
        $this->makeMainDomain($carol, 'shop.zone.test');

        $response = $this->postJson('/api/projects/bob/clone', ['new_username' => 'bzc', 'domain' => 'zone.test']);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        $this->assertNull(User::findByUsername('bzc'));
    }

    public function test_the_staging_command_refuses_it_in_the_same_words(): void
    {
        $this->app->instance(System::class, CopiesNothing::system());

        $this->artisan('project:staging', ['project' => 'bob', '--new-username' => 'bzs', '--domain' => 'x.a.test'])
            ->expectsOutput('x.a.test is under a.test, which belongs to another project, so only that project can use names under it.')
            ->assertExitCode(1);

        $this->assertNull(User::findByUsername('bzs'));
    }

    public function test_a_copy_may_use_names_below_its_sources_own_domain(): void
    {
        $this->postJson('/api/projects/bob/clone', ['new_username' => 'bzc'])->assertStatus(201);
        $this->postJson('/api/projects/bob/staging', ['new_username' => 'bzs', 'domain' => 'shop.bob.example.test'])->assertStatus(202);

        $this->assertSame('shop.bob.example.test', User::findByUsername('bzs')?->domain);
        $this->assertSame('clone.bob.example.test', User::findByUsername('bzc')?->domain);
    }

    public function test_the_sites_base_domain_is_refused_as_a_copys_domain(): void
    {
        Setting::setRuntimeSettings(['default_wildcard_domain' => 'sites.example.test']);

        $response = $this->postJson('/api/projects/bob/staging', ['new_username' => 'bzs', 'domain' => 'sites.example.test']);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'domain');
        $response->assertJsonPath('problems.0.code', SitesBaseDomain::CODE);
        $this->assertNull(User::findByUsername('bzs'));
        Queue::assertNothingPushed();
    }

    private function assertRefused(TestResponse $response, string $field): void
    {
        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', $field);
        $response->assertJsonPath('problems.0.code', NewDomain::IN_OTHER_PROJECT);
        $this->assertSame(['alice', 'bob'], User::query()->orderBy('id')->pluck('username')->all());
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }
}
