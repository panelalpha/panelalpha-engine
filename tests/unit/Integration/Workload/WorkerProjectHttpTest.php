<?php

namespace Tests\Integration\Workload;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Project\ProvisionEnvironment;
use App\Lib\Project\SystemProvisionEnvironment;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System\Project\Dind\WorkerHealth;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * `workload` over the API: a worker is created with no domain, set later with the project's routes following at the
 * redeploy that queues, kept from taking domains, and shown with what its process is doing.
 */
class WorkerProjectHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->app->instance(ProvisionEnvironment::class, new class(new SystemProvisionEnvironment) implements ProvisionEnvironment
        {
            public function __construct(private readonly ProvisionEnvironment $host) {}

            public function usernameRowExists(string $username): bool
            {
                return $this->host->usernameRowExists($username);
            }

            public function usernameAvailableOnHost(string $username): bool
            {
                return $this->host->usernameAvailableOnHost($username);
            }

            public function usernameHolders(string $username): array
            {
                return $this->host->usernameHolders($username);
            }

            public function templates(): array
            {
                return ['default', 'dind'];
            }

            public function domainOrAliasExists(string $domain): bool
            {
                return $this->host->domainOrAliasExists($domain);
            }

            public function freeDedicatedIpExists(int $family): bool
            {
                return $this->host->freeDedicatedIpExists($family);
            }
        });
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        foreach (['botone', 'alice'] as $username) {
            DeployLogger::deleteUserLogs($username);
        }
        parent::tearDown();
    }

    public function test_a_worker_is_created_with_no_domain(): void
    {
        $this->postJson('/api/projects', ['name' => 'botone', 'runtime' => 'container', 'build' => ['workload' => 'worker']])
            ->assertStatus(202);

        $user = User::findByUsernameOrFail('botone');
        $this->assertSame(Workload::WORKER, $user->getWorkloadSetting());
        $this->assertNull($user->getMainDomain());
        $this->assertSame(0, Domain::query()->count());
        $this->assertNotSame('', (string) $user->domain, 'the name stays reserved for the project');
        $this->assertTrue(Workload::domainWithdrawn($user), 'running as web later gives it a domain');
        Queue::assertPushed(DeployProject::class);
    }

    public function test_a_worker_is_not_created_with_a_domain(): void
    {
        $this->postJson('/api/projects', [
            'name' => 'botone',
            'runtime' => 'container',
            'domain' => ['name' => 'bot.example.test', 'tunnel' => 'none'],
            'build' => ['workload' => 'worker'],
        ])->assertStatus(422)->assertJsonPath('problems.0.field', 'build.workload');

        $this->assertNull(User::findByUsername('botone'));
    }

    public function test_a_worker_is_not_created_with_a_tunnel(): void
    {
        $this->postJson('/api/projects', [
            'name' => 'botone',
            'runtime' => 'container',
            'domain' => ['tunnel' => 'panelalpha'],
            'build' => ['workload' => 'worker'],
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'build.workload')
            ->assertJsonPath('problems.0.message', 'A worker has no domain to tunnel to: leave the tunnel out, or create a web project.');

        $this->postJson('/api/users', ['username' => 'bottwo', 'template' => 'dind', 'tunnel' => 'cloudflare', 'workload' => 'worker'])
            ->assertStatus(422);

        $this->assertNull(User::findByUsername('botone'));
        $this->assertNull(User::findByUsername('bottwo'));
    }

    public function test_an_unknown_workload_is_refused(): void
    {
        $this->postJson('/api/projects', ['name' => 'botone', 'runtime' => 'container', 'build' => ['workload' => 'cron']])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'build.workload');
    }

    public function test_a_project_never_deployed_only_stores_the_setting(): void
    {
        $this->makeUser('alice', ['template' => 'dind']);

        $this->putJson('/api/projects/alice', ['workload' => 'worker'])
            ->assertOk()
            ->assertJsonMissingPath('task');

        $this->assertSame(Workload::WORKER, User::findByUsernameOrFail('alice')->getWorkloadSetting());
        Queue::assertNotPushed(RebuildProject::class);
    }

    public function test_a_deployed_web_project_set_to_worker_is_redeployed(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'deploy_strategy' => 'node', Workload::DETAIL => Workload::WEB]);
        $this->makeMainDomain($user, 'alice.example.test');

        $this->putJson('/api/projects/alice', ['workload' => 'worker'])
            ->assertOk()
            ->assertJsonPath('task.details.action', 'rebuild');

        $this->assertSame(Workload::WORKER, User::findByUsernameOrFail('alice')->getWorkloadSetting());
        Queue::assertPushed(RebuildProject::class, static fn (RebuildProject $job): bool => $job->action === 'rebuild');
    }

    public function test_a_worker_keeps_no_domain_besides_its_main_one(): void
    {
        $user = $this->makeUser('alice', ['template' => 'dind', 'deploy_strategy' => 'node']);
        $this->makeMainDomain($user, 'alice.example.test');
        Domain::create(['user_id' => $user->id, 'domain' => 'shop.example.test', 'type' => 'addon', 'details' => []]);

        $this->putJson('/api/projects/alice', ['workload' => 'worker'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'workload');

        $this->assertNull(User::findByUsernameOrFail('alice')->getWorkloadSetting());
        Queue::assertNotPushed(RebuildProject::class);
    }

    public function test_a_php_hosting_project_cannot_be_a_worker(): void
    {
        $this->makeUser('alice', ['template' => 'default']);

        $this->putJson('/api/projects/alice', ['workload' => 'worker'])->assertStatus(422);
    }

    public function test_a_worker_takes_no_domain(): void
    {
        $this->makeUser('alice', ['template' => 'dind', Workload::DETAIL => Workload::WORKER]);

        $this->postJson('/api/projects/alice/domains', ['domain' => 'shop.example.test', 'type' => 'addon'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');
        $this->assertSame(0, Domain::query()->count());
    }

    public function test_a_worker_shows_no_domain_and_what_its_process_does(): void
    {
        $worker = ['service' => 'app', 'container' => 'project-app-1', 'state' => 'running', 'exit_code' => null, 'restarts' => 2,
            'started_at' => '2026-11-26T10:00:00Z', 'uptime_seconds' => 90, 'log_tail' => ['tick']];
        $this->makeUser('alice', ['template' => 'dind', Workload::DETAIL => Workload::WORKER, WorkerHealth::DETAIL => [$worker]]);

        $this->getJson('/api/projects/alice')
            ->assertOk()
            ->assertJsonPath('data.domain', null)
            ->assertJsonPath('data.app.workload', 'worker')
            ->assertJsonPath('data.app.public_url', null)
            ->assertJsonPath('data.app.workers.0.restarts', 2)
            ->assertJsonPath('data.app.workers.0.log_tail.0', 'tick');
    }

    public function test_a_web_project_shows_its_domain_and_runs_no_workers(): void
    {
        $this->makeUser('alice', ['template' => 'dind'], 'alice.example.test');

        $this->getJson('/api/projects/alice')
            ->assertOk()
            ->assertJsonPath('data.domain', 'alice.example.test')
            ->assertJsonPath('data.app.workload', 'web')
            ->assertJsonPath('data.app.workers', null);
    }
}
