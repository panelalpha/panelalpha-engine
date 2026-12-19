<?php

namespace Tests\Integration\Project;

use App\Exceptions\ProjectBusyException;
use App\Jobs\FillProject;
use App\Jobs\RestoreBackupInto;
use App\Lib\Backup\BackupUse;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\RestoreSource;
use App\Lib\Task\ProcessTreeKiller;
use App\Lib\Task\TaskCanceller;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A project another one is being made or filled from is not deleted under it: a fill copied whatever project held
 * the name by the time it ran, and a restore-into sent together with the delete lost its backup half way.
 */
class ProjectDeleteWhileReadTest extends TestCase
{
    use InMemoryDatabase;
    use MockeryPHPUnitIntegration;

    private string $name;

    /** @var list<string> */
    private array $destroyed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->name = 'drd' . bin2hex(random_bytes(4));
        $this->beforeApplicationDestroyed(fn () => DeployLogger::deleteUserLogs($this->name));
    }

    public function test_a_queued_fill_of_another_project_from_it_refuses_the_delete(): void
    {
        $source = $this->makeUser($this->name);
        $fill = $this->task(FillProject::class, $this->name . 'dst', ['from' => $source->username, 'action' => 'attach_copy']);

        $e = $this->refusal(fn () => $this->deleter()->delete($source));

        $this->assertStringStartsWith("Project '{$this->name}' is busy: project fill task {$fill->id} is queued.", $e->getMessage());
        $this->assertSame(409, $e->getCode());
        $this->assertSame([], $this->destroyed);
        $this->assertSame(Task::STATUS_QUEUED, $fill->refresh()->status, 'the fill is not cancelled with its source');
    }

    public function test_a_running_fill_of_another_project_from_it_refuses_the_delete(): void
    {
        $source = $this->makeUser($this->name);
        $fill = $this->task(FillProject::class, $this->name . 'dst', ['from' => $source->username, 'action' => 'attach_copy']);
        $this->assertTrue($fill->markRunning('job-1'));

        $e = $this->refusal(fn () => $this->deleter()->delete($source));

        $this->assertStringContainsString("project fill task {$fill->id} is running", $e->getMessage());
        $this->assertSame([], $this->destroyed);
    }

    public function test_a_finished_fill_does_not_hold_its_source(): void
    {
        $source = $this->makeUser($this->name);
        $fill = $this->task(FillProject::class, $this->name . 'dst', ['from' => $source->username, 'action' => 'attach_copy']);
        $this->assertTrue($fill->markRunning('job-1'));
        $fill->markCompleted();

        $this->deleter()->delete($source);

        $this->assertSame([$this->name], $this->destroyed);
    }

    /** The restore holds the backup before it creates its project, and has no task until that project exists. */
    public function test_a_restore_into_still_creating_its_project_refuses_deleting_the_backups_project(): void
    {
        $source = $this->makeUser($this->name);
        $backup = $this->backupOf($source);
        $refusal = null;

        BackupUse::restoringInto($backup, function () use ($source, &$refusal): Task {
            $refusal = $this->refusal(fn () => $this->deleter()->delete($source));

            return $this->task(RestoreBackupInto::class, $this->name . 'rst', ['source' => $source->username, 'backup_id' => 1]);
        });

        $this->assertNotNull($refusal);
        $this->assertSame("Project '{$this->name}' is busy: one of its backups is being restored into a new project. Wait for it to finish.", $refusal->getMessage());
        $this->assertSame([], $this->destroyed);
    }

    public function test_once_the_restore_into_has_queued_its_task_and_finished_the_backups_project_can_be_deleted(): void
    {
        $source = $this->makeUser($this->name);
        $backup = $this->backupOf($source);
        $restore = BackupUse::restoringInto($backup, fn (): Task => $this->task(RestoreBackupInto::class, $this->name . 'rst', ['source' => $source->username, 'backup_id' => $backup->id]));
        $this->assertTrue($restore->markRunning('job-1'));
        $restore->markCompleted();

        $this->deleter()->delete($source);

        $this->assertSame([$this->name], $this->destroyed);
    }

    /** A delete that took the project's lock first is what the restore-into finds once it holds the backup. */
    public function test_a_restore_into_sent_while_the_backups_project_is_being_deleted_is_refused_before_it_creates_anything(): void
    {
        $source = $this->makeUser($this->name);
        $backup = $this->backupOf($source);
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);

        try {
            app(ProjectRestore::class)->queueFrom(
                Mockery::mock(RestoreSource::class),
                $backup,
                new NewProjectInput(['username' => $this->name . 'rst', 'email' => 'a@example.test'], 'new_username'),
                $source,
            );
            $this->fail('The restore-into was not refused.');
        } catch (ProjectBusyException $e) {
            $this->assertSame("Project '{$this->name}' is being deleted. Wait for it to finish.", $e->getMessage());
        } finally {
            $delete->release();
        }

        $this->assertNull(User::findByUsername($this->name . 'rst'));
        $this->assertFalse(Task::query()->where('job_type', RestoreBackupInto::class)->exists());
        $this->assertFalse(BackupUse::isReservedForRestoreInto($backup->id), 'the refused restore lets go of the backup');
    }

    private function deleter(): ProjectDeleter
    {
        $killer = Mockery::mock(ProcessTreeKiller::class);
        $killer->shouldNotReceive('kill');

        $deleter = new class (new TaskCanceller($killer), static fn (): bool => false) extends ProjectDeleter {
            /** @var callable(User): void */
            public $onDestroy;

            protected function destroy(User $user, bool $keepBackups): array
            {
                ($this->onDestroy)($user);

                return [];
            }
        };
        $deleter->onDestroy = function (User $user): void {
            $this->destroyed[] = $user->username;
        };

        return $deleter;
    }

    private function task(string $jobType, string $username, array $details = []): Task
    {
        return Task::start(jobType: $jobType, queue: 'default', username: $username, details: $details);
    }

    private function backupOf(User $user): BackupRecord
    {
        $container = new BackupContainer();
        $container->name = 'store-' . bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = sys_get_temp_dir();
        $container->credentials = null;
        $container->save();

        $backup = new BackupRecord();
        $backup->user_id = $user->id;
        $backup->username = $user->username;
        $backup->container_id = $container->id;
        $backup->async_status = ['backup' => 'completed'];
        $backup->save();

        return $backup;
    }

    private function refusal(callable $delete): ProjectBusyException
    {
        try {
            $delete();
        } catch (ProjectBusyException $e) {
            return $e;
        }
        $this->fail('The delete was not refused.');
    }
}
