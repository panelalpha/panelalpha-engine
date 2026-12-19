<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackupInto;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Project\ProjectRebuild;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A project a restore-into is still making is busy until the restore ends: a backup taken beside it completed with an
 * empty tree, and a rebuild was accepted only to fail on the restore's lock.
 */
class PendingRestoreIntoTargetBusyHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    /** @var list<string> */
    private array $names = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();

        $this->storageRoot = sys_get_temp_dir() . '/pa-restore-into-busy-' . bin2hex(random_bytes(4));
        mkdir($this->storageRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storageRoot));
        array_map(DeployLogger::deleteUserLogs(...), $this->names);
        parent::tearDown();
    }

    public function test_a_backup_of_a_project_whose_restore_into_is_queued_is_refused(): void
    {
        $target = $this->pendingTarget();
        $restore = $this->restoreInto($target);

        $response = $this->postJson("/api/projects/{$target->username}/backups", ['container' => (string) $this->localContainer()->id]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', ProjectBusyException::TASK);
        $response->assertJsonPath('problems.0.task_id', $restore->id);
        $this->assertStringContainsString("restore into a new project task {$restore->id} is queued", (string) $response->json('message'));
        $this->assertSame(0, BackupRecord::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_backup_of_a_project_whose_restore_into_is_running_is_refused(): void
    {
        $target = $this->pendingTarget();
        $restore = $this->restoreInto($target);
        $restore->markRunning('job-1');

        $response = $this->postJson("/api/projects/{$target->username}/backups", ['container' => (string) $this->localContainer()->id]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString("restore into a new project task {$restore->id} is running", (string) $response->json('message'));
        $this->assertSame(0, BackupRecord::query()->count());
        Queue::assertNothingPushed();
    }

    /** The new project is saved before its restore's task: a backup sent in between is refused too. */
    public function test_a_backup_of_a_project_made_for_a_restore_into_whose_task_is_not_queued_yet_is_refused(): void
    {
        $target = $this->pendingTarget();

        $response = $this->postJson("/api/projects/{$target->username}/backups", ['container' => (string) $this->localContainer()->id]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('being restored from a backup', (string) $response->json('message'));
        $this->assertSame(0, BackupRecord::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_rebuild_of_a_project_whose_restore_into_is_queued_is_refused(): void
    {
        $target = $this->pendingTarget();
        $restore = $this->restoreInto($target);
        $started = false;

        try {
            app(ProjectRebuild::class)->whileIdle($target, static function () use (&$started): void {
                $started = true;
            });
            $this->fail('The rebuild was not refused.');
        } catch (ProjectBusyException $e) {
            $this->assertSame(['code' => ProjectBusyException::TASK, 'task_id' => $restore->id], $e->problem());
        }

        $this->assertFalse($started);
    }

    public function test_a_project_whose_restore_into_has_finished_is_backed_up(): void
    {
        $target = $this->pendingTarget();
        $restore = $this->restoreInto($target);
        $restore->markRunning('job-1');
        $restore->markCompleted();
        $target->status = 'active';
        $target->mergeAsyncStatus(['restore' => 'completed']);
        $target->save();

        $response = $this->postJson("/api/projects/{$target->username}/backups", ['container' => (string) $this->localContainer()->id]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, BackupRecord::query()->count());
    }

    /** What a restore-into saves before it queues its task ({@see \App\Lib\Project\ProjectRestore::createTarget()}). */
    private function pendingTarget(): User
    {
        $target = $this->makeUser('rst' . bin2hex(random_bytes(4)), ['template' => 'default', 'async_status' => ['restore' => 'pending']]);
        $target->status = 'pending';
        $target->save();
        $this->names[] = $target->username;

        return $target;
    }

    private function restoreInto(User $target): Task
    {
        return Task::start(
            jobType: RestoreBackupInto::class,
            queue: 'default',
            username: $target->username,
            details: ['source' => 'src', 'target' => $target->username, 'backup_id' => 7, 'action' => 'restore_into'],
        );
    }

    private function localContainer(): BackupContainer
    {
        $container = new BackupContainer();
        $container->name = 'store-' . bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = $this->storageRoot;
        $container->credentials = null;
        $container->save();

        return $container;
    }
}
