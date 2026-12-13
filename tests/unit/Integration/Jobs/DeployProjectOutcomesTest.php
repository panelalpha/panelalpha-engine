<?php

namespace Tests\Integration\Jobs;

use App\Exceptions\DeployAlreadyRunningException;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Task\DeployLogTail;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * What a deploy job writes onto its task around a pipeline it does not run:
 * the first log line, a partial outcome, a failure that kept the log's tail.
 */
class DeployProjectOutcomesTest extends TestCase
{
    use InMemoryDatabase;

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->name = 'dpo' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        DeployLogger::stopStreaming();
        DeployLogger::deleteUserLogs($this->name);
        parent::tearDown();
    }

    public function test_a_partial_deploy_of_a_classic_project_records_its_warnings(): void
    {
        $user = $this->makeUser($this->name);
        $task = $this->task();
        $job = $this->job($user, function (User $user, ?DeployLogger $logger): void {
            $this->assertNull($logger);
            $user->setDetails(['deployment_status' => 'partial', 'deployment_warnings' => ['cron not installed']]);
            $user->save();
        });

        $job->attachTask($task)->handle();

        $task->refresh();
        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertSame('partial', $task->details['deployment_status']);
        $this->assertSame(['cron not installed'], $task->details['deployment_warnings']);
    }

    public function test_a_partial_deploy_without_warnings_records_only_the_status(): void
    {
        $user = $this->makeUser($this->name);
        $task = $this->task();

        $this->job($user, function (User $user): void {
            $user->setDetails(['deployment_status' => 'partial']);
            $user->save();
        })->attachTask($task)->handle();

        $task->refresh();
        $this->assertSame('partial', $task->details['deployment_status']);
        $this->assertArrayNotHasKey('deployment_warnings', $task->details);
    }

    public function test_a_git_deploy_opens_its_log_with_the_repository_without_its_credentials(): void
    {
        $user = $this->makeUser($this->name, ['git_repo' => 'https://deployer:s3cret@github.com/acme/app.git']);
        $task = $this->task();

        $this->job($user, function (User $user, ?DeployLogger $logger): void {
            $this->assertNotNull($logger);
        })->attachTask($task)->handle();

        $logs = implode("\n", TaskLog::query()->where('task_id', $task->id)->pluck('log')->all());
        $this->assertStringContainsString('Deploy started (source: git, repo: ', $logs);
        $this->assertStringContainsString('github.com/acme/app.git', $logs);
        $this->assertStringNotContainsString('s3cret', $logs);
    }

    public function test_a_deploy_without_a_task_runs_and_records_nothing(): void
    {
        $user = $this->makeUser($this->name);
        $ran = false;

        $this->job($user, function () use (&$ran): void {
            $ran = true;
        })->handle();

        $this->assertTrue($ran);
        $this->assertSame(0, Task::query()->count());
    }

    public function test_a_failure_whose_log_tail_was_kept_points_the_message_at_the_task_log(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $task = $this->task();
        $job = $this->job($user, function (User $user, ?DeployLogger $logger, callable $keepTail): void {
            $logger->info('Building image');
            $keepTail($logger);
            throw ValidationException::withMessages(['build' => ['npm ci exited 1.']]);
        });

        try {
            $job->attachTask($task)->handle();
            $this->fail('A failed deploy ended the job cleanly.');
        } catch (\RuntimeException $e) {
            $this->assertSame(DeployLogTail::retarget('npm ci exited 1.'), $e->getMessage());
        }

        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        $this->assertStringContainsString('Building image', implode("\n", TaskLog::query()->where('task_id', $task->id)->pluck('log')->all()));
    }

    /**
     * Terminating a project right after its create: the delete holds the account's lock, and the create's deploy waits
     * for it to let go rather than fail at once and leave the project active with no container.
     */
    public function test_a_deploy_waits_for_a_delete_that_refuses_and_runs(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $task = $this->task();
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);
        $ran = false;

        $this->job($user, function (User $user, ?DeployLogger $logger) use (&$ran): void {
            $this->assertNotNull($logger);
            $ran = true;
        }, static function () use ($delete): void {
            $delete->release();
        })->attachTask($task)->handle();

        $this->assertTrue($ran, 'the deploy ran once the delete let go');
        $this->assertSame(Task::STATUS_COMPLETED, $task->refresh()->status);
    }

    public function test_a_deploy_that_waited_for_a_delete_that_went_through_is_cancelled(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $task = $this->task();
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);
        $ran = false;

        $this->job($user, function () use (&$ran): void {
            $ran = true;
        }, static function () use ($delete, $user): void {
            User::query()->whereKey($user->getKey())->delete();
            $delete->release();
        })->attachTask($task)->handle();

        $this->assertFalse($ran, 'nothing is deployed into a project that is gone');
        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
    }

    public function test_a_delete_that_keeps_the_lock_still_fails_the_deploy_after_the_wait(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $task = $this->task();
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);
        $pauses = 0;
        $ran = false;

        try {
            $this->job($user, function () use (&$ran): void {
                $ran = true;
            }, static function () use (&$pauses): void {
                $pauses++;
            })->attachTask($task)->handle();
            $this->fail('The deploy ran while a delete held the lock.');
        } catch (DeployAlreadyRunningException) {
        } finally {
            $delete->release();
        }

        $this->assertFalse($ran);
        $this->assertSame(75, $pauses, 'fifteen seconds, five checks a second');
        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
    }

    public function test_a_failed_job_fails_an_unfinished_task_with_a_reason(): void
    {
        $task = $this->task();

        (new DeployProject($this->name))->attachTask($task)->failed(null);

        $task->refresh();
        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame('Deploy job failed', $task->details['error']);
    }

    private function task(): Task
    {
        return Task::start(jobType: DeployProject::class, queue: 'default', username: $this->name);
    }

    /**
     * @param  callable(User, ?DeployLogger, callable): void  $pipeline
     * @param  null|callable(): void  $pause  one step of the wait for a delete holding the account's lock
     */
    private function job(User $user, callable $pipeline, ?callable $pause = null): DeployProject
    {
        return new class ($user->username, $pipeline, (int) $user->id, $pause) extends DeployProject {
            /** @var callable */
            private $pipeline;

            /** @var ?callable */
            private $pause;

            public function __construct(string $username, callable $pipeline, int $userId, ?callable $pause)
            {
                parent::__construct($username, userId: $userId);
                $this->pipeline = $pipeline;
                $this->pause = $pause;
            }

            protected function runDeployment(User $user, ?DeployLogger $logger, callable $keepTail): void
            {
                ($this->pipeline)($user, $logger, $keepTail);
            }

            protected function pauseForDelete(): void
            {
                if ($this->pause === null) {
                    throw new \LogicException('The deploy waited for a delete nobody held.');
                }
                ($this->pause)();
            }
        };
    }
}
