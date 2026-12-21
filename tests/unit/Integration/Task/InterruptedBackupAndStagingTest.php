<?php

namespace Tests\Integration\Task;

use App\Jobs\CopyProject;
use App\Jobs\CreateBackup;
use App\Jobs\CreateStaging;
use App\Jobs\DeleteBackup;
use App\Jobs\PushState;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Lib\Task\TaskReconciler;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Backup\StagingDirectory;
use App\System\Projects;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * When a killed worker or a core restart retires the task, the reconciler runs the job's own failed() for it, so a
 * backup or a staging copy does not stay `running` for good.
 */
class InterruptedBackupAndStagingTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    private static function gone(): callable
    {
        return static fn (Task $t): bool => false;
    }

    /** @param array<string, mixed> $details */
    /** A push's projects exist before it is queued: the reconciler settles none made after. */
    private function madeBeforeTheTask(string ...$usernames): void
    {
        User::query()->whereIn('username', $usernames)->update(['created_at' => now()->subHour()]);
    }

    private function runningTask(string $jobType, string $username, array $details): Task
    {
        $task = Task::start(jobType: $jobType, queue: 'default', username: $username, details: $details);
        $task->markRunning('h-'.bin2hex(random_bytes(4)));
        $task->queued_at = now()->subMinutes(5);
        $task->started_at = now()->subMinutes(5);
        $task->save();

        return $task->refresh();
    }

    private function backup(User $user, string $operation): BackupRecord
    {
        $container = new BackupContainer;
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = sys_get_temp_dir();
        $container->credentials = null;
        $container->save();
        $backup = BackupRecord::prepare($user, $container, 'api', kind: 'manual');
        if ($operation !== 'backup') {
            $backup->setBackupStatus('completed');
        }
        match ($operation) {
            'backup' => $backup->setBackupStatus('running'),
            'restore' => $backup->setRestoreStatus('running'),
            'delete' => $backup->setDeleteStatus('running'),
        };
        $backup->save();

        return $backup;
    }

    public function test_a_backup_whose_worker_died_is_recorded_failed_and_can_be_deleted(): void
    {
        $user = $this->makeUser('wp1', ['template' => 'default']);
        foreach ([CreateBackup::class => 'backup', RestoreBackup::class => 'restore', DeleteBackup::class => 'delete'] as $job => $operation) {
            $backup = $this->backup($user, $operation);
            $task = $this->runningTask($job, $user->username, ['backup_id' => $backup->id, 'action' => $operation]);
            $backup->recordTask($operation, $task);

            TaskReconciler::reconcile(isPending: self::gone());

            $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status, $job);
            $backup->refresh();
            $status = match ($operation) {
                'backup' => $backup->backupStatus(),
                'restore' => $backup->restoreStatus(),
                'delete' => $backup->deleteStatus(),
            };
            $this->assertSame('failed', $status, $job);
            $this->assertSame(TaskReconciler::interruptedMessage($task), $backup->error, $job);
        }
    }

    /** Its failed() removes what it had uploaded too, as a backup that fails while running does: no items, no size. */
    public function test_a_backup_whose_worker_died_keeps_no_partial_items(): void
    {
        $user = $this->makeUser('wp5', ['template' => 'default']);
        $backup = $this->backup($user, 'backup');
        BackupItem::query()->create(['backup_id' => $backup->id, 'remote_path' => 'wp5/'.$backup->id.'/home.tar.gz', 'size_bytes' => 88080384, 'details' => []]);
        $task = $this->runningTask(CreateBackup::class, $user->username, ['backup_id' => $backup->id, 'action' => 'backup']);
        $backup->recordTask('backup', $task);

        TaskReconciler::reconcile(isPending: self::gone());

        $backup->refresh();
        $this->assertSame('failed', $backup->backupStatus());
        $this->assertSame(TaskReconciler::BACKUP_INTERRUPTED, $backup->error);
        $this->assertSame(0, BackupItem::query()->where('backup_id', $backup->id)->count());
    }

    /** The staging copy a core restart left in the core container stayed there until the container was recreated. */
    public function test_a_backup_or_restore_whose_worker_died_leaves_no_staging_copy(): void
    {
        $user = $this->makeUser('wp6', ['template' => 'default']);
        foreach ([CreateBackup::class => 'backup', RestoreBackup::class => 'restore'] as $job => $operation) {
            $backup = $this->backup($user, $operation);
            $staging = StagingDirectory::root().'/wp6/'.$backup->id;
            if (! is_dir($staging)) {
                mkdir($staging, 0700, true);
            }
            file_put_contents($staging.'/home.tar.gz', 'partial');
            $task = $this->runningTask($job, $user->username, ['backup_id' => $backup->id, 'action' => $operation]);
            $backup->recordTask($operation, $task);

            TaskReconciler::reconcile(isPending: self::gone());

            $this->assertSame('failed', $operation === 'backup' ? $backup->refresh()->backupStatus() : $backup->refresh()->restoreStatus(), $job);
            $this->assertDirectoryDoesNotExist($staging, $job);
        }
    }

    public function test_a_finished_backup_is_left_as_it_is(): void
    {
        $user = $this->makeUser('wp2', ['template' => 'default']);
        $backup = $this->backup($user, 'backup');
        $backup->setBackupStatus('completed');
        $backup->save();
        $this->runningTask(CreateBackup::class, $user->username, ['backup_id' => $backup->id, 'action' => 'backup']);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame('completed', $backup->refresh()->backupStatus());
        $this->assertNull($backup->error);
    }

    public function test_a_staging_copy_whose_worker_died_is_failed_and_its_destination_removed(): void
    {
        $source = $this->makeUser('wp3', ['template' => 'default']);
        $dest = $this->makeUser('wp3s', ['template' => 'default', 'async_status' => ['staging' => 'running']]);
        $dest->status = 'pending';
        $dest->staging = $source->id;
        $dest->created_at = now()->subMinutes(6);
        $dest->save();
        $destroyed = $this->fakeProjects();
        $task = $this->runningTask(CreateStaging::class, 'wp3s', ['source' => 'wp3', 'dest' => 'wp3s', 'action' => 'staging', 'copy_databases' => true]);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertSame(['wp3s'], $destroyed->getArrayCopy());
        $this->assertSame('failed', User::findByUsername('wp3s')?->getDetails()['async_status']['staging'] ?? null);
    }

    public function test_a_staging_destination_that_is_no_longer_pending_is_left_alone(): void
    {
        $this->makeUser('wp4', ['template' => 'default']);
        $dest = $this->makeUser('wp4s', ['template' => 'default']);
        $dest->status = 'active';
        $dest->created_at = now()->subMinutes(6);
        $dest->save();
        $destroyed = $this->fakeProjects();
        $this->runningTask(CreateStaging::class, 'wp4s', ['source' => 'wp4', 'dest' => 'wp4s', 'action' => 'staging']);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame([], $destroyed->getArrayCopy());
        $this->assertSame('active', User::findByUsername('wp4s')?->status);
    }

    /**
     * A push killed mid-flight must not leave its target at `async_status.push: running`, which blocks push, rebuild,
     * create-staging and delete on both projects.
     */
    public function test_a_push_whose_worker_died_settles_its_target_as_failed(): void
    {
        $this->makeUser('live1', ['template' => 'default', 'async_status' => ['push' => 'completed']]);
        $this->makeUser('stg1', ['template' => 'default', 'async_status' => ['staging' => 'completed', 'push' => 'running']]);
        $this->fakeProjects();
        $this->madeBeforeTheTask('stg1', 'live1');
        $task = $this->runningTask(PushState::class, 'stg1', [
            'action' => 'push', 'source' => 'live1', 'target' => 'stg1', 'files' => true, 'databases' => true, 'tables' => null,
        ]);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        $target = User::findByUsername('stg1');
        $this->assertSame('failed', $target?->asyncStatus()['push'] ?? null);
        $this->assertSame(TaskReconciler::PUSH_INTERRUPTED, $target?->getDetails()['error'] ?? null);
    }

    public function test_a_push_that_settled_before_the_sweep_is_left_as_it_ended(): void
    {
        $this->makeUser('live2', ['template' => 'default']);
        $this->makeUser('stg2', ['template' => 'default', 'async_status' => ['push' => 'completed']]);
        $this->fakeProjects();
        $this->runningTask(PushState::class, 'stg2', ['action' => 'push', 'source' => 'live2', 'target' => 'stg2']);

        TaskReconciler::reconcile(isPending: self::gone());

        $target = User::findByUsername('stg2');
        $this->assertSame('completed', $target?->asyncStatus()['push'] ?? null);
        $this->assertNull($target?->getDetails()['error'] ?? null);
    }

    /** A push that had put everything in place when its worker died is finished, and its task says so. */
    public function test_a_push_whose_worker_died_once_it_was_in_place_is_finished(): void
    {
        $this->makeUser('stg3', ['template' => 'default']);
        $this->makeUser('live3', ['template' => 'default', 'async_status' => ['push' => 'running']]);
        $this->fakeProjects(settledPush: 'completed');
        $this->madeBeforeTheTask('stg3', 'live3');
        $task = $this->runningTask(PushState::class, 'live3', [
            'action' => 'push', 'source' => 'stg3', 'target' => 'live3', 'files' => true, 'databases' => true, 'tables' => null,
        ]);

        TaskReconciler::reconcile(isPending: self::gone());

        $task->refresh();
        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertSame(TaskReconciler::PUSH_FINISHED, $task->details['reconciled'] ?? null);
    }

    public function test_a_push_whose_worker_died_before_it_was_in_place_is_rolled_back_and_says_so(): void
    {
        $this->makeUser('stg4', ['template' => 'default']);
        $this->makeUser('live4', ['template' => 'default', 'async_status' => ['push' => 'running']]);
        $this->fakeProjects(settledPush: 'rolled_back');
        $this->madeBeforeTheTask('stg4', 'live4');
        $task = $this->runningTask(PushState::class, 'live4', [
            'action' => 'push', 'source' => 'stg4', 'target' => 'live4', 'files' => true, 'databases' => true, 'tables' => null,
        ]);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertSame(TaskReconciler::PUSH_ROLLED_BACK, $task->details['reconciled'] ?? null);
        $target = User::findByUsername('live4');
        $this->assertSame('failed', $target?->asyncStatus()['push'] ?? null);
        $this->assertSame(TaskReconciler::PUSH_ROLLED_BACK, $target?->getDetails()['error'] ?? null);
    }

    /** A clone or copy killed mid-copy would leave an empty project that reads as a working one. */
    public function test_a_copy_whose_worker_died_is_removed(): void
    {
        $this->makeUser('src5', ['template' => 'default']);
        $copy = $this->makeUser('copy5', ['template' => 'default']);
        $copy->created_at = now()->subMinutes(6);
        $copy->save();
        $destroyed = $this->fakeProjects();
        $task = $this->runningTask(CopyProject::class, 'copy5', ['username' => 'copy5', 'action' => 'clone', 'from' => 'src5', 'copy_databases' => true]);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $this->assertSame(TaskReconciler::COPY_INTERRUPTED, $task->details['reconciled'] ?? null);
        $this->assertSame(['copy5'], $destroyed->getArrayCopy());
    }

    public function test_a_project_made_under_the_copys_name_after_the_task_is_left_alone(): void
    {
        $this->makeUser('src6', ['template' => 'default']);
        $later = $this->makeUser('copy6', ['template' => 'default']);
        $later->created_at = now();
        $later->save();
        $destroyed = $this->fakeProjects();
        $this->runningTask(CopyProject::class, 'copy6', ['username' => 'copy6', 'action' => 'clone', 'from' => 'src6']);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame([], $destroyed->getArrayCopy());
    }

    /** A restore into a new project killed mid-task would leave it `pending` for good. */
    public function test_a_restore_into_a_new_project_whose_worker_died_leaves_it_failed_with_the_reason(): void
    {
        $source = $this->makeUser('src7', ['template' => 'default']);
        $backup = $this->backup($source, 'backup');
        $backup->setBackupStatus('completed');
        $backup->save();
        $target = $this->makeUser('rest7', ['template' => 'default', 'async_status' => ['restore' => 'pending']]);
        $target->status = 'pending';
        $target->created_at = now()->subMinutes(6);
        $target->save();
        $this->fakeProjects();
        $task = $this->runningTask(RestoreBackupInto::class, 'rest7', ['source' => 'src7', 'target' => 'rest7', 'backup_id' => $backup->id, 'action' => 'restore_into']);

        TaskReconciler::reconcile(isPending: self::gone());

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
        $target = User::findByUsernameOrFail('rest7');
        $this->assertSame('active', $target->status);
        $this->assertSame('failed', $target->asyncStatus()['restore'] ?? null);
        $this->assertSame(TaskReconciler::RESTORE_INTO_INTERRUPTED, $target->getDetails()['error'] ?? null);
    }

    /** @return \ArrayObject<int, string> the projects destroyed */
    private function fakeProjects(?string $settledPush = null): \ArrayObject
    {
        $destroyed = new \ArrayObject;
        $this->app->instance(System::class, new class($destroyed, $settledPush) extends System
        {
            /** @param \ArrayObject<int, string> $destroyed */
            public function __construct(private \ArrayObject $destroyed, private ?string $settledPush) {}

            public function projects(): Projects
            {
                $projects = Mockery::mock(Projects::class);
                $projects->allows('settleInterruptedPush')->andReturn($this->settledPush);

                return $projects;
            }

            public function project(User $model): Project
            {
                $project = Mockery::mock(Project::class);
                $project->allows('destroy')->andReturnUsing(function () use ($model): void {
                    $this->destroyed[] = $model->username;
                });
                $project->allows('copyVolumesForClone')->andReturnNull();

                return $project;
            }
        });

        return $destroyed;
    }
}
