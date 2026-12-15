<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Runtime;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A suspend or unsuspend saves the status before it changes the vhosts and the app. A process that dies in between
 * (a core restart, an OOM kill) left a suspended project serving its site, or an active one with its app stopped;
 * the scheduled project:suspension:reapply finishes it.
 */
class ProjectSuspendInterruptedHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> the compose actions asked of the project's app, in order */
    private array $actions = [];

    private InterruptibleSystem $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $runtime = Mockery::mock(Dind::class)->shouldIgnoreMissing();
        $runtime->shouldReceive('projectAction')->andReturnUsing(function (string $action): array {
            $this->actions[] = $action;

            return ['stdout' => '', 'stderr' => '', 'exit_code' => 0];
        });
        $this->host = new InterruptibleSystem($runtime);
        $this->app->instance(System::class, $this->host);
    }

    public function test_a_suspend_that_died_before_the_vhosts_and_the_app_is_applied_again(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->host->dieOnDomains = true;

        $this->putJson('/api/projects/shop/suspend')->assertStatus(500);
        $this->assertTrue(User::findByUsernameOrFail('shop')->isSuspended());
        $this->assertSame([], $this->actions);

        $this->host->dieOnDomains = false;
        $this->travel(3)->minutes();
        $this->assertSame(0, Artisan::call('project:suspension:reapply'));

        $this->assertSame(['stop'], $this->actions);
        $this->assertSame(['shop'], $this->host->domainsRebuilt);
    }

    public function test_the_suspend_of_a_php_hosting_project_is_applied_again(): void
    {
        $this->makeUser('blog', ['UID' => 1001, 'GID' => 1001]);
        $this->host->classic = true;
        $this->host->dieOnDomains = true;

        $this->putJson('/api/projects/blog/suspend')->assertStatus(500);

        $this->host->dieOnDomains = false;
        $this->travel(3)->minutes();
        $this->assertSame(0, Artisan::call('project:suspension:reapply'));

        $this->assertSame(['blog'], $this->host->domainsRebuilt);
    }

    public function test_an_unsuspend_that_died_before_the_app_started_is_applied_again(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $user->status = 'suspended';
        $user->save();
        $this->host->dieOnRuntimeCall = 2;

        $this->putJson('/api/projects/shop/unsuspend')->assertStatus(500);
        $this->assertSame('active', User::findByUsernameOrFail('shop')->status);
        $this->assertSame([], $this->actions);

        $this->host->dieOnRuntimeCall = 0;
        $this->travel(3)->minutes();
        $this->assertSame(0, Artisan::call('project:suspension:reapply'));

        $this->assertSame(['start'], $this->actions);
        $this->assertSame(['shop'], $this->host->domainsRebuilt);
    }

    /** A request still running owns its change: the sweep waits out its grace before it applies anything. */
    public function test_a_suspend_still_in_its_grace_is_left_to_its_request(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->host->dieOnDomains = true;
        $this->putJson('/api/projects/shop/suspend')->assertStatus(500);
        $this->host->dieOnDomains = false;

        $this->assertSame(0, Artisan::call('project:suspension:reapply'));
        $this->assertSame([], $this->actions);

        $this->travel(3)->minutes();
        $this->assertSame(0, Artisan::call('project:suspension:reapply'));
        $this->assertSame(['stop'], $this->actions);
    }

    public function test_a_finished_suspend_is_not_applied_again(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);

        $this->putJson('/api/projects/shop/suspend')->assertOk();
        $this->travel(3)->minutes();
        $this->assertSame(0, Artisan::call('project:suspension:reapply'));

        $this->assertSame(['stop'], $this->actions);
        $this->assertSame(['shop'], $this->host->domainsRebuilt);
    }

    public function test_an_interrupted_suspend_is_applied_once(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->host->dieOnDomains = true;
        $this->putJson('/api/projects/shop/suspend')->assertStatus(500);
        $this->host->dieOnDomains = false;

        $this->travel(3)->minutes();
        Artisan::call('project:suspension:reapply');
        Artisan::call('project:suspension:reapply');

        $this->assertSame(['stop'], $this->actions);
    }
}

/** A host whose vhost rebuild, or the n-th look at a project's runtime, can fail as a process killed there stops. */
class InterruptibleSystem extends FileLoginsSystem
{
    public bool $dieOnDomains = false;

    public int $dieOnRuntimeCall = 0;

    public int $runtimeCalls = 0;

    public bool $classic = false;

    /** @var list<string> */
    public array $domainsRebuilt = [];

    public function __construct(private readonly Runtime $fake) {}

    public function rebuildProjectDomains(User $user): bool
    {
        if ($this->dieOnDomains) {
            throw new \RuntimeException('killed');
        }
        $this->domainsRebuilt[] = $user->username;

        return true;
    }

    public function project(User $model): ProjectAggregate
    {
        return new class($this, $model) extends ProjectAggregate
        {
            public function __construct(private readonly InterruptibleSystem $host, User $user)
            {
                parent::__construct($host, $user);
            }

            public function runtime(): Runtime
            {
                return $this->host->runtimeFor();
            }
        };
    }

    public function runtimeFor(): Runtime
    {
        $this->runtimeCalls++;
        if ($this->dieOnRuntimeCall > 0 && $this->runtimeCalls === $this->dieOnRuntimeCall) {
            throw new \RuntimeException('killed');
        }

        return $this->classic ? Mockery::mock(Runtime::class)->shouldIgnoreMissing() : $this->fake;
    }
}
