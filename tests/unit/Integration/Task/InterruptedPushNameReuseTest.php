<?php

namespace Tests\Integration\Task;

use App\Jobs\PushState;
use App\Lib\Task\TaskReconciler;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Projects;
use ArrayObject;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A push task left running by a dead worker is scoped to the projects it was started for. After its target name is
 * deleted and reused by a later project, the stale task must not settle the new project's push.
 */
class InterruptedPushNameReuseTest extends TestCase
{
    use InMemoryDatabase;

    private ArrayObject $settled;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->settled = new ArrayObject;
        $settled = $this->settled;
        $this->app->instance(System::class, new class($settled) extends System
        {
            public function __construct(private ArrayObject $settled) {}

            public function projects(): Projects
            {
                $projects = Mockery::mock(Projects::class);
                $projects->allows('settleInterruptedPush')->andReturnUsing(function (string $target): string {
                    $this->settled[] = $target;

                    return 'completed';
                });

                return $projects;
            }
        });
    }

    public function test_a_stale_push_task_does_not_settle_a_reused_target_created_after_it(): void
    {
        $this->makeUser('live1', ['template' => 'default']);
        User::query()->where('username', 'live1')->update(['created_at' => now()->subDay()]);

        $this->makeUser('stg1', ['template' => 'default', 'async_status' => ['staging' => 'completed', 'push' => 'running']]);

        $task = Task::start(jobType: PushState::class, queue: 'default', username: 'stg1', details: [
            'action' => 'push', 'source' => 'live1', 'target' => 'stg1', 'files' => true, 'databases' => true, 'tables' => null,
        ]);
        $task->queued_at = now()->subHour();
        $task->save();
        $task->markRunning('h-'.bin2hex(random_bytes(4)));

        TaskReconciler::reconcile(isPending: static fn (Task $t): bool => false);

        $this->assertSame([], $this->settled->getArrayCopy());
        $this->assertSame('running', User::findByUsername('stg1')?->asyncStatus()['push'] ?? null);
    }
}
