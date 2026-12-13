<?php

namespace Tests\Integration\Task;

use App\Jobs\DeployProject;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Task\TaskReconciler;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reboot during a create's first deploy killed its worker; the task was retired, but the project read as a
 * working one with nothing in it, outside the failed list and with nothing to retry.
 */
class InterruptedFirstDeployTest extends SqliteTaskTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('username');
            $table->string('status')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    /** @param array<string, mixed> $details */
    private function project(string $username, array $details = [], ?\DateTimeInterface $createdAt = null): User
    {
        $user = new User;
        $user->username = $username;
        $user->status = 'active';
        $user->details = $details;
        $user->created_at = $createdAt ?? now()->subMinutes(10);
        $user->save();

        return $user;
    }

    private function runningTask(string $username, string $jobType = DeployProject::class): Task
    {
        $task = Task::start(jobType: $jobType, queue: 'default', username: $username);
        $task->markRunning('h-'.$username);
        $task->queued_at = now()->subMinutes(5);
        $task->started_at = now()->subMinutes(5);
        $task->save();

        return $task->refresh();
    }

    /** A deploy left `running` by a process that is gone, its lock free. */
    private function orphanedDeploy(string $username): void
    {
        $logger = DeployLogger::start($username);
        $logger->stage(DeployLogger::STAGE_RUNNING);
        unset($logger);
        gc_collect_cycles();
    }

    private static function gone(): callable
    {
        return static fn (Task $t): bool => false;
    }

    public function test_a_first_deploy_whose_worker_died_records_the_project_failed(): void
    {
        $this->project('wp');
        $task = $this->runningTask('wp');

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $user = User::findByUsername('wp');
        $this->assertSame('failed', $user?->getDeploymentStatus());
        $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $user?->getDetails()['error'] ?? null);
        $this->assertFalse((bool) $user?->hasDeployedBefore(), 'listed with the failed installs, which skip deployed_before');
    }

    public function test_a_first_deploy_failed_by_its_closed_log_records_that_reason(): void
    {
        $username = 'logged'.bin2hex(random_bytes(3));
        $this->project($username);
        $task = $this->runningTask($username);
        $logger = DeployLogger::start($username);
        $logger->stage(DeployLogger::STAGE_RUNNING);
        unset($logger);
        gc_collect_cycles();

        try {
            $this->assertContains($username, DeployLogger::settleOrphanedDeploys());
            TaskReconciler::reconcile(isPending: static fn (Task $t): bool => true);

            $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
            $this->assertSame('failed', User::findByUsername($username)?->getDeploymentStatus());
            $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, User::findByUsername($username)?->getDetails()['error'] ?? null);
        } finally {
            DeployLogger::deleteUserLogs($username);
        }
    }

    /** A reboot killed the worker: retired before the sweep had closed its log, the task was `cancelled` with no reason. */
    public function test_a_deploy_whose_worker_died_fails_with_the_reason_its_log_is_closed_with(): void
    {
        $username = 'reboot'.bin2hex(random_bytes(3));
        $this->project($username);
        $task = $this->runningTask($username);
        $task->details = array_merge($task->details ?? [], [Task::WORKER => ['pid' => getmypid(), 'start' => '0']]);
        $task->save();
        $logger = DeployLogger::start($username);
        $logger->stage(DeployLogger::STAGE_RUNNING);
        unset($logger);
        gc_collect_cycles();

        try {
            $this->assertTrue(TaskReconciler::retireIfWorkerGone($task->refresh()));

            $task->refresh();
            $this->assertSame(Task::STATUS_FAILED, $task->status);
            $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $task->details['error'] ?? null);
            $this->assertSame(DeployLogger::STATUS_FAILED, DeployLogger::readLatestFor($username)['status'] ?? null);
        } finally {
            DeployLogger::deleteUserLogs($username);
        }
    }

    /** Closed in its log only, a first deploy left the project `active` with no outcome until a task sweep recorded it. */
    public function test_closing_a_first_deploy_left_running_records_the_project_failed(): void
    {
        $username = 'closed'.bin2hex(random_bytes(3));
        $this->project($username);
        $this->orphanedDeploy($username);

        try {
            $this->assertContains($username, DeployLogger::settleOrphanedDeploys());

            $user = User::findByUsername($username);
            $this->assertSame('failed', $user?->getDeploymentStatus());
            $this->assertSame(DeployLogger::INTERRUPTED_MESSAGE, $user?->getDetails()['error'] ?? null);
            $this->assertFalse((bool) $user?->hasDeployedBefore());
        } finally {
            DeployLogger::deleteUserLogs($username);
        }
    }

    /** A redeploy cut short is recorded as a failed redeploy is: failed, and deployed before. */
    public function test_closing_a_redeploy_left_running_records_it_failed_after_the_deploy_that_served(): void
    {
        $username = 'redeploy'.bin2hex(random_bytes(3));
        $this->project($username, ['deployment_status' => 'success']);
        $this->orphanedDeploy($username);

        try {
            $this->assertContains($username, DeployLogger::settleOrphanedDeploys());

            $details = User::findByUsername($username)?->getDetails() ?? [];
            $this->assertSame('failed', $details['deployment_status'] ?? null);
            $this->assertTrue($details['deployed_before'] ?? false);
        } finally {
            DeployLogger::deleteUserLogs($username);
        }
    }

    public function test_a_project_that_served_keeps_its_status(): void
    {
        $this->project('served', ['deployment_status' => 'success']);
        $this->runningTask('served');

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame('success', User::findByUsername('served')?->getDeploymentStatus());
    }

    public function test_a_project_created_again_under_the_name_is_not_the_one_the_task_deployed(): void
    {
        $this->runningTask('again');
        $this->project('again', [], now());

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame('unknown', User::findByUsername('again')?->getDeploymentStatus());
    }

    public function test_an_interrupted_rebuild_leaves_the_project_alone(): void
    {
        $this->project('rebuilt');
        $this->runningTask('rebuilt', RebuildProject::class);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame('unknown', User::findByUsername('rebuilt')?->getDeploymentStatus());
    }
}
