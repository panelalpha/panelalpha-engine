<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\RebuildProject;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Runtime;
use Mockery;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A suspended container project's front answered 503 while its app kept running: its scheduled jobs ran and it kept
 * its CPU and memory. Its containers are stopped, with them and their volumes kept, and started on unsuspend.
 */
class ProjectSuspendContainerAppHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> the compose actions asked of the project's app, in order */
    private array $actions = [];

    private int $exitCode = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $runtime = Mockery::mock(Dind::class)->shouldIgnoreMissing();
        $runtime->shouldReceive('projectAction')->andReturnUsing(function (string $action): array {
            $this->actions[] = $action;

            return ['stdout' => '', 'stderr' => $this->exitCode === 0 ? '' : 'Cannot connect to the Docker daemon', 'exit_code' => $this->exitCode];
        });
        $this->app->instance(System::class, new class($runtime) extends FileLoginsSystem
        {
            public function __construct(private readonly Runtime $fake) {}

            public function project(User $model): ProjectAggregate
            {
                return new class($this, $model, $this->fake) extends ProjectAggregate
                {
                    public function __construct(System $system, User $user, private readonly Runtime $fake)
                    {
                        parent::__construct($system, $user);
                    }

                    public function runtime(): Runtime
                    {
                        return $this->fake;
                    }
                };
            }
        });
    }

    public function test_a_suspend_stops_the_app_of_a_container_project(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);

        $this->putJson('/api/projects/shop/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->assertSame(['stop'], $this->actions);
    }

    public function test_an_unsuspend_starts_it_again(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $user->status = 'suspended';
        $user->save();

        $this->putJson('/api/projects/shop/unsuspend')->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame(['start'], $this->actions);
    }

    public function test_an_app_stopped_on_request_before_stays_stopped_after_the_unsuspend(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'app_stopped_by_request' => true]);
        $user->status = 'suspended';
        $user->save();

        $this->putJson('/api/projects/shop/unsuspend')->assertOk();

        $this->assertSame([], $this->actions);
    }

    /** The front already refuses the site, which is what a suspend is first for. */
    public function test_an_app_that_could_not_be_stopped_leaves_the_project_suspended(): void
    {
        $this->exitCode = 1;
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);

        $this->putJson('/api/projects/shop/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->assertSame(['stop'], $this->actions);
        $this->assertTrue(User::findByUsernameOrFail('shop')->isSuspended());
    }

    /** A queued task would start the app again, or a backup keep it up, behind a 200 that claims it stopped. */
    public function test_a_suspend_of_a_busy_container_project_is_refused_and_leaves_it_active(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $task = Task::start(jobType: RebuildProject::class, queue: 'default', username: 'shop');

        $this->putJson('/api/projects/shop/suspend')
            ->assertStatus(409)
            ->assertJsonPath('code', 'deploy_busy_task')
            ->assertJsonPath('task_id', $task->id);

        $this->assertSame([], $this->actions);
        $this->assertFalse(User::findByUsernameOrFail('shop')->isSuspended());
    }

    public function test_a_suspend_during_a_backup_of_a_container_project_is_refused(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        Task::start(jobType: CreateBackup::class, queue: 'default', username: 'shop');

        $this->putJson('/api/projects/shop/suspend')->assertStatus(409)->assertJsonPath('code', 'project_busy_task');

        $this->assertSame([], $this->actions);
        $this->assertFalse(User::findByUsernameOrFail('shop')->isSuspended());
    }

    public function test_an_unsuspend_of_a_busy_container_project_is_refused_and_leaves_it_suspended(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $user->status = 'suspended';
        $user->save();
        Task::start(jobType: CreateBackup::class, queue: 'default', username: 'shop');

        $this->putJson('/api/projects/shop/unsuspend')->assertStatus(409)->assertJsonPath('code', 'project_busy_task');

        $this->assertSame([], $this->actions);
        $this->assertTrue(User::findByUsernameOrFail('shop')->isSuspended());
    }

    /** Nothing waits on the app: an app stopped on request stays down whatever the unsuspend does. */
    public function test_an_unsuspend_of_a_busy_project_whose_app_was_stopped_on_request_goes_on(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'app_stopped_by_request' => true]);
        $user->status = 'suspended';
        $user->save();
        Task::start(jobType: CreateBackup::class, queue: 'default', username: 'shop');

        $this->putJson('/api/projects/shop/unsuspend')->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame([], $this->actions);
    }
}
