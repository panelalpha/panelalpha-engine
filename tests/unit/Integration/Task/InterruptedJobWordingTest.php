<?php

namespace Tests\Integration\Task;

use App\Jobs\CopyProject;
use App\Jobs\CreateBackup;
use App\Jobs\DeleteBackup;
use App\Jobs\PushState;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Jobs\RestoreStoredInto;
use App\Lib\Task\TaskReconciler;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A backup, restore or push cut off by a host restart is recorded in its own words: there is no deploy to run again.
 */
class InterruptedJobWordingTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    /** @return array<string, array{class-string, string, string}> */
    public static function backupJobs(): array
    {
        return [
            'backup' => [CreateBackup::class, 'backup', 'The backup stopped without finishing'],
            'restore' => [RestoreBackup::class, 'restore', 'The restore stopped without finishing'],
            'delete' => [DeleteBackup::class, 'delete', 'Deleting the backup stopped without finishing'],
        ];
    }

    #[DataProvider('backupJobs')]
    public function test_a_backup_job_cut_off_by_a_restart_names_the_backup_and_no_deploy(string $job, string $operation, string $opening): void
    {
        $user = $this->makeUser('wpw'.$operation, ['template' => 'default']);
        $backup = $this->backup($user, $operation);
        $task = $this->runningTask($job, $user->username, ['backup_id' => $backup->id, 'action' => $operation]);
        $backup->recordTask($operation, $task);

        TaskReconciler::reconcile(isPending: static fn (Task $t): bool => false);

        $error = (string) $backup->refresh()->error;
        $this->assertStringStartsWith($opening, $error);
        $this->assertStringNotContainsStringIgnoringCase('deploy', $error);
        $this->assertSame($error, $task->refresh()->details['reconciled'] ?? null);
    }

    public function test_a_push_cut_off_by_a_restart_names_the_push_and_no_deploy(): void
    {
        $this->makeUser('livew', ['template' => 'default']);
        $this->makeUser('stgw', ['template' => 'default', 'async_status' => ['staging' => 'completed', 'push' => 'running']]);
        $this->app->instance(System::class, new class extends System
        {
            public function __construct() {}

            public function project(User $model): Project
            {
                $project = Mockery::mock(Project::class);
                $project->allows('destroy')->andReturnNull();

                return $project;
            }
        });
        User::query()->whereIn('username', ['livew', 'stgw'])->update(['created_at' => now()->subHour()]);
        $this->runningTask(PushState::class, 'stgw', [
            'action' => 'push', 'source' => 'livew', 'target' => 'stgw', 'files' => true, 'databases' => true, 'tables' => null,
        ]);

        TaskReconciler::reconcile(isPending: static fn (Task $t): bool => false);

        $error = (string) (User::findByUsername('stgw')?->getDetails()['error'] ?? '');
        $this->assertStringStartsWith('The push stopped without finishing', $error);
        $this->assertStringNotContainsStringIgnoringCase('deploy', $error);
    }

    /** @return array<string, array{class-string, string}> */
    public static function newProjectJobs(): array
    {
        return [
            'restore of a backup into a new project' => [RestoreBackupInto::class, 'The restore into this project stopped without finishing'],
            'restore from a template or backup store' => [RestoreStoredInto::class, 'The restore into this project stopped without finishing'],
            'copy of a project' => [CopyProject::class, 'The copy into this project stopped without finishing'],
        ];
    }

    /** These fill a project the request made; it has no deploy of its own to run again. */
    #[DataProvider('newProjectJobs')]
    public function test_a_restore_or_copy_into_a_new_project_cut_off_by_a_restart_names_it_and_no_deploy(string $job, string $opening): void
    {
        $user = $this->makeUser('newp'.substr(md5($job), 0, 6), ['template' => 'default']);
        $task = $this->runningTask($job, $user->username, []);

        TaskReconciler::reconcile(isPending: static fn (Task $t): bool => false);

        $message = (string) ($task->refresh()->details['reconciled'] ?? '');
        $this->assertStringStartsWith($opening, $message);
        $this->assertStringNotContainsStringIgnoringCase('Deploy again', $message);
        $this->assertStringNotContainsStringIgnoringCase('deploy', $message);
        $this->assertSame(TaskReconciler::interruptedMessage($task), $message);
    }

    /** @param array<string, mixed> $details */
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
}
