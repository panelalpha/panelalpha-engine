<?php

namespace Tests\Integration\Task;

use App\Jobs\PushState;
use App\Lib\Task\TaskReconciler;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A push cut off after it began may already have changed its target's files or databases, so it is recorded failed
 * with a text that says so, never cancelled, which reads as "nothing happened".
 */
class InterruptedPushIsFailedTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->app->instance(System::class, new class extends System
        {
            public function __construct() {}

            public function project(User $model): Project
            {
                $project = Mockery::mock(Project::class);
                $project->allows('copyVolumesForClone')->andReturnNull();

                return $project;
            }
        });
    }

    public function test_a_push_whose_worker_died_is_failed_and_says_the_target_may_hold_part_of_it(): void
    {
        $this->makeUser('live1', ['template' => 'default']);
        $this->makeUser('stg1', ['template' => 'default', 'async_status' => ['staging' => 'completed', 'push' => 'running']]);
        $task = Task::start(jobType: PushState::class, queue: 'default', username: 'stg1', details: [
            'action' => 'push', 'source' => 'live1', 'target' => 'stg1', 'files' => true, 'databases' => true, 'tables' => null,
        ]);
        $task->markRunning('h-'.bin2hex(random_bytes(4)));

        TaskReconciler::reconcile(isPending: static fn (Task $t): bool => false);

        $task->refresh();
        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $error = (string) ($task->details['error'] ?? '');
        $this->assertStringContainsString('may already hold part of what was pushed', $error);
        $target = User::findByUsername('stg1');
        $this->assertSame('failed', $target?->asyncStatus()['push'] ?? null);
        $this->assertSame($error, $target?->getDetails()['error'] ?? null);
    }
}
