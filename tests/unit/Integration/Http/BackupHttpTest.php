<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\CreateStaging;
use App\Jobs\DeleteBackup;
use App\Jobs\PushState;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Http\OutboundUrl;
use App\Lib\Project\ProjectRebuild;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\BackupSchedule;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

class BackupHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();

        $this->storageRoot = sys_get_temp_dir() . '/pa-backup-http-' . bin2hex(random_bytes(4));
        mkdir($this->storageRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->storageRoot));
        OutboundUrl::setResolverForTests(null);
        parent::tearDown();
    }

    public function test_a_git_project_on_a_non_dind_template_is_a_dind_runtime(): void
    {
        $user = $this->makeUser('gitproject', ['template' => 'default', 'git_repo' => 'https://example.test/app.git']);

        $this->assertTrue($user->project()->runsInDind());
    }

    public function test_creating_a_backup_refuses_an_empty_selection(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
            'files' => false,
            'databases' => false,
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'nothing_to_back_up');
    }

    public function test_a_backup_field_it_does_not_have_is_refused_before_anything_is_queued(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
            'contents' => ['files' => false],
            'container_id' => $container->id,
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'contents');
        $response->assertJsonPath('problems.0.code', 'unknown_field');
        $response->assertJsonPath('problems.1.field', 'container_id');
        Queue::assertNothingPushed();
        $this->assertSame(0, BackupRecord::query()->where('user_id', $user->id)->count());
    }

    public function test_a_backup_of_only_the_databases_of_a_project_without_any_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
            'files' => false,
            'databases' => true,
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'databases');
        $response->assertJsonPath('problems.0.code', 'nothing_to_back_up');
        Queue::assertNothingPushed();
        $this->assertSame(0, BackupRecord::query()->where('user_id', $user->id)->count());

        $user->pgsqlDatabases()->create(['database' => $user->username . '_pg']);
        $this->assertSame(202, $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
            'files' => false,
        ])->getStatusCode(), 'a PostgreSQL database is one too');
    }

    public function test_creating_a_classic_backup_records_kind_and_contents_and_queues_the_job(): void
    {
        $user = $this->classicUser();
        $user->mysqlDatabases()->create(['database' => $user->username . '_wp']);
        $container = $this->localContainer();

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
            'files' => false,
            'note' => 'before the release',
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.kind', 'manual');
        $response->assertJsonPath('data.note', 'before the release');
        $response->assertJsonPath('data.contents.files', false);
        $response->assertJsonPath('data.contents.databases', true);

        $backupId = (int) $response->json('data.id');
        Queue::assertPushed(CreateBackup::class, static fn (CreateBackup $job): bool => $job->backupId === $backupId);

        $record = BackupRecord::query()->findOrFail($backupId);
        $this->assertSame('manual', $record->kind);
        $this->assertSame(['files' => false, 'databases' => true], $record->contents);
    }

    public function test_each_operation_keeps_its_own_task_id_and_task_id_names_the_latest(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $created = $this->postJson("/api/projects/{$user->username}/backups", ['container' => (string) $container->id]);
        $this->assertSame(202, $created->getStatusCode(), (string) $created->getContent());
        $backupTask = $this->taskOf(CreateBackup::class);
        $created->assertJsonPath('data.async_status.backup_task_id', $backupTask);
        $created->assertJsonPath('data.async_status.task_id', $backupTask);

        $backup = $this->withHomeItem(BackupRecord::query()->findOrFail((int) $created->json('data.id')));
        $backup->setBackupStatus('completed');
        $backup->save();
        Task::query()->findOrFail($backupTask)->markCompleted();

        $restored = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true]);
        $this->assertSame(202, $restored->getStatusCode(), (string) $restored->getContent());
        $restoreTask = $this->taskOf(RestoreBackup::class);
        $restored->assertJsonPath('data.async_status.backup_task_id', $backupTask);
        $restored->assertJsonPath('data.async_status.restore_task_id', $restoreTask);
        $restored->assertJsonPath('data.async_status.task_id', $restoreTask);
        Task::query()->findOrFail($restoreTask)->markCompleted();

        $deleted = $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}");
        $this->assertSame(202, $deleted->getStatusCode(), (string) $deleted->getContent());
        $deleteTask = $this->taskOf(DeleteBackup::class);
        $deleted->assertJsonPath('data.async_status.backup_task_id', $backupTask);
        $deleted->assertJsonPath('data.async_status.restore_task_id', $restoreTask);
        $deleted->assertJsonPath('data.async_status.delete_task_id', $deleteTask);
        $deleted->assertJsonPath('data.async_status.task_id', $deleteTask);
    }

    public function test_deleting_a_backup_is_refused_while_its_restore_is_queued_or_running(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());

        $restored = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true]);
        $this->assertSame(202, $restored->getStatusCode(), (string) $restored->getContent());
        $restoreTask = Task::query()->findOrFail($this->taskOf(RestoreBackup::class));

        foreach (['queued' => static fn () => null, 'running' => static fn () => $restoreTask->markRunning()] as $state => $enter) {
            $enter();
            $deleted = $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}");
            $this->assertSame(409, $deleted->getStatusCode(), $state.': '.$deleted->getContent());
            $deleted->assertJsonPath('code', 'backup_restoring');
        }

        Queue::assertNotPushed(DeleteBackup::class);
        $this->assertNull($backup->refresh()->deleteStatus());

        $restoreTask->markCompleted();
        $this->assertSame(202, $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}")->getStatusCode());
    }

    public function test_deleting_a_backup_is_refused_while_it_is_restored_into_a_new_project(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $restoreInto = Task::start(
            jobType: RestoreBackupInto::class,
            queue: 'default',
            username: 'copyproj',
            details: ['source' => $user->username, 'target' => 'copyproj', 'backup_id' => $backup->id, 'action' => 'restore_into'],
        );

        foreach (['queued' => static fn () => null, 'running' => static fn () => $restoreInto->markRunning()] as $state => $enter) {
            $enter();
            $deleted = $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}");
            $this->assertSame(409, $deleted->getStatusCode(), $state.': '.$deleted->getContent());
            $deleted->assertJsonPath('code', 'backup_restoring');
        }
        Queue::assertNotPushed(DeleteBackup::class);
        $this->assertNull($backup->refresh()->deleteStatus());

        $restoreInto->markCompleted();
        $this->assertSame(202, $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}")->getStatusCode());
    }

    /** A delete sent right after the create ran beside the CreateBackup job writing the same backup. */
    public function test_deleting_a_backup_is_refused_while_it_is_being_created(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $created = $this->postJson("/api/projects/{$user->username}/backups", ['container' => (string) $container->id]);
        $this->assertSame(202, $created->getStatusCode(), (string) $created->getContent());
        $backupId = (int) $created->json('data.id');
        $createTask = Task::query()->findOrFail($this->taskOf(CreateBackup::class));

        foreach (['queued' => static fn () => null, 'running' => static fn () => $createTask->markRunning()] as $state => $enter) {
            $enter();
            $deleted = $this->deleteJson("/api/projects/{$user->username}/backups/{$backupId}");
            $this->assertSame(409, $deleted->getStatusCode(), $state.': '.$deleted->getContent());
            $deleted->assertJsonPath('code', 'backup_creating');
        }
        Queue::assertNotPushed(DeleteBackup::class);

        $createTask->markCompleted();
        $this->assertSame(202, $this->deleteJson("/api/projects/{$user->username}/backups/{$backupId}")->getStatusCode());
    }

    /** Five deletes of one backup sent together queued five DeleteBackup jobs. */
    public function test_a_backup_already_being_deleted_is_not_deleted_again(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());

        $this->assertSame(202, $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}")->getStatusCode());
        foreach (range(1, 4) as $_) {
            $again = $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}");
            $this->assertSame(409, $again->getStatusCode(), (string) $again->getContent());
            $again->assertJsonPath('code', 'backup_deleting');
        }

        Queue::assertPushed(DeleteBackup::class, 1);
        $this->assertSame(1, Task::query()->where('job_type', DeleteBackup::class)->count());
    }

    public function test_restoring_a_backup_is_refused_while_it_is_being_deleted(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());

        $deleted = $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}");
        $this->assertSame(202, $deleted->getStatusCode(), (string) $deleted->getContent());

        $restored = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true]);
        $this->assertSame(409, $restored->getStatusCode(), (string) $restored->getContent());
        $restored->assertJsonPath('code', 'backup_deleting');
        Queue::assertNotPushed(RestoreBackup::class);
        $this->assertNull($backup->refresh()->restoreStatus());
    }

    /** A delete sent between the restore's check and its record cannot also be queued. */
    public function test_a_restore_checks_and_records_under_the_lock_a_delete_takes(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $probe = new \ArrayObject();
        $lock = $this->storageRoot . '/queue.lock';
        // Where the restore records its task: a delete arriving now must wait for the backup's lock.
        $this->app->instance(ProjectRebuild::class, new class($backup->id, $probe, $lock) extends ProjectRebuild {
            public function __construct(private int $backupId, private \ArrayObject $probe, private string $lock)
            {
            }

            protected function lockQueue(DeployLogPaths $paths)
            {
                $delete = Cache::lock('backup-delete:' . $this->backupId, 10);
                $this->probe['delete_could_lock'] = $delete->get();
                if ($this->probe['delete_could_lock']) {
                    $delete->release();
                }

                return fopen($this->lock, 'c');
            }
        });

        $restored = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true]);

        $this->assertSame(202, $restored->getStatusCode(), (string) $restored->getContent());
        $this->assertFalse($probe['delete_could_lock'], 'a delete could take the backup while the restore was being recorded');
        $this->assertTrue(Cache::lock('backup-delete:' . $backup->id, 10)->get(), 'the lock is let go once the restore is queued');
    }

    public function test_a_second_backup_while_the_first_is_only_queued_says_queued_not_busy_running(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $first = $this->postJson("/api/projects/{$user->username}/backups", ['container' => (string) $container->id]);
        $this->assertSame(202, $first->getStatusCode(), (string) $first->getContent());
        $task = $this->taskOf(CreateBackup::class);

        $second = $this->postJson("/api/projects/{$user->username}/backups", ['container' => (string) $container->id]);

        $this->assertSame(409, $second->getStatusCode(), (string) $second->getContent());
        $this->assertSame(
            "Project '{$user->username}' is busy: backup task {$task} is queued. Cancel task {$task} or wait for it to finish.",
            $second->json('message'),
        );
        $second->assertJsonPath('code', 'project_busy_task');
        $this->assertSame(1, BackupRecord::query()->count());
    }

    public function test_creating_a_backup_is_refused_while_a_push_is_running(): void
    {
        $user = $this->busyUser('push');
        $container = $this->localContainer();

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project '{$user->username}' is busy: a push is running. Wait for it to finish.", $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_creating_a_backup_is_refused_while_a_staging_copy_is_running(): void
    {
        $user = $this->busyUser('staging');
        $container = $this->localContainer();

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project '{$user->username}' is busy: a staging copy is running. Wait for it to finish.", $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_restoring_a_backup_is_refused_while_a_push_is_running(): void
    {
        $user = $this->busyUser('push');
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project '{$user->username}' is busy: a push is running. Wait for it to finish.", $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertNull($backup->refresh()->restoreStatus());
    }

    public function test_creating_a_backup_is_refused_while_a_staging_copy_reads_from_the_project(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $copy = $this->copyReadingFrom($user, CreateStaging::class);

        $response = $this->postJson("/api/projects/{$user->username}/backups", [
            'container' => (string) $container->id,
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringStartsWith("Project '{$user->username}' is busy: staging copy task {$copy->id} is running.", (string) $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_restoring_a_backup_is_refused_while_a_push_reads_from_the_project(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);
        $copy = $this->copyReadingFrom($user, PushState::class);

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringStartsWith("Project '{$user->username}' is busy: push task {$copy->id} is running.", (string) $response->json('message'));
        Queue::assertNothingPushed();
        $this->assertNull($backup->refresh()->restoreStatus());
    }

    public function test_an_id_that_is_not_a_whole_number_is_a_404(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);
        $oversized = '99999999999999999999';

        $requests = [
            ['GET', "/api/backup-containers/abc"],
            ['DELETE', "/api/backup-containers/xyz"],
            ['POST', "/api/backup-containers/1x/test"],
            ['GET', "/api/backup-containers/{$oversized}"],
            ['GET', "/api/projects/{$user->username}/backups/abc"],
            ['GET', "/api/projects/{$user->username}/backups/{$backup->id}.5"],
            ['GET', "/api/projects/{$user->username}/backups/{$oversized}"],
            ['GET', "/api/projects/{$user->username}/backups/{$backup->id}/items/nope/download"],
            ['POST', "/api/projects/{$user->username}/backups/abc/restore", ['confirm' => true]],
        ];
        foreach ($requests as $request) {
            [$method, $uri] = $request;
            $response = $this->json($method, $uri, $request[2] ?? []);
            $this->assertSame(404, $response->getStatusCode(), "{$method} {$uri}: " . $response->getContent());
        }
    }

    public function test_listing_filters_by_kind(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $this->completedBackup($user, $container, 'manual');
        $this->completedBackup($user, $container, 'scheduled');

        $response = $this->getJson("/api/projects/{$user->username}/backups?kind=scheduled");

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('scheduled', $response->json('data.0.kind'));
    }

    public function test_restoring_volumes_on_classic_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
            'only' => ['volumes' => ['dbdata']],
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'volumes_not_applicable');
    }

    public function test_a_restore_filter_that_selects_no_item_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
            'only' => ['databases' => ['no_such_db']],
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'only');
        $response->assertJsonPath('problems.0.code', 'no_matching_items');
        Queue::assertNothingPushed();
    }

    /** A misspelt name in `exclude` restored the very database it was meant to keep. */
    public function test_a_restore_filter_naming_a_database_the_backup_does_not_hold_is_refused(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $database = new BackupItem();
        $database->backup_id = $backup->id;
        $database->remote_path = $backup->username . '/' . $backup->id . '/database-shop.sql.gz';
        $database->size_bytes = 1;
        $database->details = ['type' => 'database', 'name' => $user->username . '_shop', 'sha256' => hash('sha256', 'shop')];
        $database->save();

        foreach ([
            'only.databases' => ['only' => ['files' => true, 'databases' => ['nosuch']]],
            'exclude.databases' => ['exclude' => ['databases' => ['nosuch']]],
        ] as $field => $filter) {
            $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true, ...$filter]);

            $this->assertSame(422, $response->getStatusCode(), $field . ' ' . $response->getContent());
            $response->assertJsonPath('problems.0.field', $field);
            $response->assertJsonPath('problems.0.code', 'unknown_database');
            $this->assertStringContainsString('nosuch', (string) $response->json('problems.0.message'));
        }
        Queue::assertNothingPushed();
        $this->assertNull($backup->fresh()?->restore_details);
    }

    public function test_an_only_filter_that_names_no_part_is_refused_not_a_full_restore(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);

        foreach ([['files' => false], ['files' => false, 'databases' => []]] as $only) {
            $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
                'confirm' => true,
                'only' => $only,
            ]);

            $this->assertSame(422, $response->getStatusCode(), json_encode($only).' '.$response->getContent());
            $response->assertJsonPath('problems.0.field', 'only');
            $response->assertJsonPath('problems.0.code', 'no_matching_items');
        }
        Queue::assertNothingPushed();
        $this->assertNull($backup->fresh()?->restore_details);
    }

    /** A container project's files come back only by a swap, so keeping them is refused. */
    public function test_keeping_the_files_of_a_container_project_is_refused_not_ignored(): void
    {
        $user = $this->makeUser('dk' . bin2hex(random_bytes(4)), ['template' => 'dind']);
        $backup = $this->completedBackup($user, $this->localContainer());

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
            'delete_existing_files' => false,
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'delete_existing_files');
        $response->assertJsonPath('problems.0.code', 'delete_existing_files_not_applicable');
        Queue::assertNothingPushed();
        $this->assertNull($backup->refresh()->restoreStatus());
    }

    public function test_a_php_hosting_project_keeps_its_files_when_asked(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
            'delete_existing_files' => false,
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RestoreBackup::class, static fn (RestoreBackup $job): bool => $job->deleteExistingFiles === false);
    }

    public function test_an_only_filter_key_that_names_no_part_of_a_backup_is_refused(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());

        foreach (['bogus' => ['bogus' => true], 'database' => ['files' => true, 'database' => true]] as $key => $only) {
            $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
                'confirm' => true,
                'only' => $only,
            ]);

            $this->assertSame(422, $response->getStatusCode(), json_encode($only).' '.$response->getContent());
            $response->assertJsonValidationErrors(["only.{$key}"]);
        }
        Queue::assertNothingPushed();
        $this->assertNull($backup->fresh()?->restore_details);
    }

    public function test_an_empty_only_object_still_restores_the_whole_backup(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
            'only' => [],
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * Five identical restores sent at once started two: the idle check and the task start must be one
     * step under the project's lock. Here a rival restore queues between the early check and the lock.
     */
    public function test_a_restore_that_lost_the_race_to_the_projects_lock_is_a_409_and_queues_nothing(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $this->rivalStartsUnderTheLock($user, RestoreBackup::class);

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertNothingPushed();
        $this->assertSame(1, Task::query()->where('job_type', RestoreBackup::class)->count(), 'only the rival');
        $this->assertNull($backup->fresh()->restoreStatus());
    }

    public function test_a_backup_that_lost_the_race_to_the_projects_lock_is_a_409_and_queues_nothing(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $this->rivalStartsUnderTheLock($user, CreateBackup::class);

        $response = $this->postJson("/api/projects/{$user->username}/backups", ['container' => (string) $container->id]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertNothingPushed();
        $this->assertSame(0, BackupRecord::query()->where('user_id', $user->id)->count());
    }

    public function test_a_restore_without_the_projects_lock_is_a_503_and_queues_nothing(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild {
            protected function lockQueue(DeployLogPaths $paths)
            {
                return null;
            }
        });

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", ['confirm' => true]);

        $this->assertSame(503, $response->getStatusCode());
        Queue::assertNothingPushed();
    }

    /** @param class-string $jobType */
    private function rivalStartsUnderTheLock(User $user, string $jobType): void
    {
        $lock = $this->storageRoot . '/queue.lock';
        $this->app->instance(ProjectRebuild::class, new class($user->username, $jobType, $lock) extends ProjectRebuild {
            public function __construct(private string $username, private string $jobType, private string $lock)
            {
            }

            protected function lockQueue(DeployLogPaths $paths)
            {
                Task::start(jobType: $this->jobType, queue: 'default', username: $this->username, details: ['action' => 'rival']);

                return fopen($this->lock, 'c');
            }
        });
    }

    public function test_restoring_the_databases_of_a_backup_of_the_files_alone_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);
        $manifest = new BackupItem();
        $manifest->backup_id = $backup->id;
        $manifest->remote_path = $backup->username . '/' . $backup->id . '/manifest.json';
        $manifest->size_bytes = 2;
        $manifest->details = ['type' => 'manifest', 'name' => 'manifest'];
        $manifest->save();

        // What the panel sends for "restore the database" alone: everything but the files.
        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
            'exclude' => ['files' => true],
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'exclude');
        $response->assertJsonPath('problems.0.code', 'no_matching_items');
        Queue::assertNothingPushed();
    }

    public function test_restoring_an_incomplete_backup_is_a_409(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $backup = new BackupRecord();
        $backup->user_id = $user->id;
        $backup->username = $user->username;
        $backup->container_id = $container->id;
        $backup->async_status = ['backup' => 'pending'];
        $backup->save();

        $response = $this->postJson("/api/projects/{$user->username}/backups/{$backup->id}/restore", [
            'confirm' => true,
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', 'backup_not_completed');
    }

    public function test_downloading_a_local_item_streams_the_exact_bytes(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);

        $response = $this->get("/api/projects/{$user->username}/backups/{$backup->id}/items/{$backup->items->first()->id}/download");

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('stub-home', $response->streamedContent());
        $this->assertStringContainsString('application/gzip', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            $user->username . '-backup-' . $backup->id . '-home.tar.gz',
            (string) $response->headers->get('Content-Disposition'),
        );
    }

    /** `Range: bytes=999999999-` on a 9-byte item answers 416, not 200 with the whole item. */
    public function test_a_range_that_starts_past_the_end_of_a_local_item_is_a_416(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $url = "/api/projects/{$user->username}/backups/{$backup->id}/items/{$backup->items->first()->id}/download";

        $response = $this->get($url, ['Range' => 'bytes=999999999-']);

        $this->assertSame(416, $response->getStatusCode());
        $this->assertSame('bytes */9', $response->headers->get('Content-Range'));
    }

    /** A shared cache in front of the API must not keep one project's archive for the next caller. */
    public function test_a_downloaded_item_is_never_cached_by_a_shared_cache(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());

        $response = $this->get("/api/projects/{$user->username}/backups/{$backup->id}/items/{$backup->items->first()->id}/download");

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
    }

    public function test_downloading_an_item_whose_object_is_gone_from_the_store_is_a_404(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($user, $container);
        $item = $backup->items->first();
        unlink($this->storageRoot . '/' . $item->remote_path);

        $response = $this->getJson("/api/projects/{$user->username}/backups/{$backup->id}/items/{$item->id}/download");

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('message', "Backup object not found: {$item->remote_path}");
    }

    /** A store that does not answer says nothing about the object: the caller is told why, not that it is gone. */
    public function test_downloading_an_item_from_a_store_that_does_not_answer_names_the_store(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->unreachableContainer());
        $item = $backup->items->first();

        $response = $this->getJson("/api/projects/{$user->username}/backups/{$backup->id}/items/{$item->id}/download");

        $this->assertSame(503, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', 'backup_storage_unavailable');
        $this->assertStringContainsString("could not be read for {$item->remote_path}", (string) $response->json('message'));
    }

    /** The delete answers 202 and queues its job; the archive must not stay downloadable until the job ran. */
    public function test_an_item_of_a_backup_being_deleted_is_not_downloaded(): void
    {
        $user = $this->classicUser();
        $backup = $this->completedBackup($user, $this->localContainer());
        $url = "/api/projects/{$user->username}/backups/{$backup->id}/items/{$backup->items->first()->id}/download";

        $this->deleteJson("/api/projects/{$user->username}/backups/{$backup->id}")->assertStatus(202);

        $response = $this->getJson($url);
        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', 'backup_deleting');
    }

    public function test_downloading_another_projects_item_is_a_404(): void
    {
        $owner = $this->classicUser();
        $other = $this->classicUser();
        $container = $this->localContainer();
        $backup = $this->completedBackup($owner, $container);

        $response = $this->get("/api/projects/{$other->username}/backups/{$backup->id}/items/{$backup->items->first()->id}/download");

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_schedule_is_null_until_set_then_returns_next_run(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $this->getJson("/api/projects/{$user->username}/backup-schedule")
            ->assertStatus(200)
            ->assertJsonPath('data', null);

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
            'keep_last' => 3,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.cron', '0 3 * * *');
        $response->assertJsonPath('data.keep_last', 3);
        $this->assertSame('03:00', \Illuminate\Support\Carbon::parse($response->json('data.next_run_at'))->setTimezone('UTC')->format('H:i'));
    }

    /** A double submit: the PUT that lost the insert to the other answered 500 on the unique user_id. */
    public function test_a_schedule_put_that_loses_the_insert_to_a_parallel_one_replaces_its_row(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        BackupSchedule::creating(static function (BackupSchedule $schedule) use ($container): void {
            if (DB::table('backup_schedules')->where('user_id', $schedule->user_id)->doesntExist()) {
                DB::table('backup_schedules')->insert([
                    'user_id' => $schedule->user_id,
                    'container_id' => $container->id,
                    'cron' => '0 1 * * *',
                    'keep_last' => 7,
                ]);
            }
        });

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
            'keep_last' => 2,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.cron', '0 3 * * *');
        $this->assertSame(1, BackupSchedule::query()->where('user_id', $user->id)->count());
        $stored = BackupSchedule::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('0 3 * * *', $stored->cron);
        $this->assertSame(2, (int) $stored->keep_last);
    }

    /** Laravel's integer rule takes true as 1, and the schedule would then keep the default 7. */
    public function test_a_boolean_keep_last_is_refused_and_nothing_is_stored(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        foreach ([true, false] as $keepLast) {
            $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
                'container' => (string) $container->id,
                'cron' => '0 3 * * *',
                'keep_last' => $keepLast,
            ]);

            $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
            $response->assertJsonValidationErrors('keep_last');
        }
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_a_disabled_schedule_reports_no_next_run(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
            'enabled' => false,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.enabled', false);
        $response->assertJsonPath('data.next_run_at', null);
        $this->getJson("/api/projects/{$user->username}/backup-schedule")->assertJsonPath('data.next_run_at', null);
    }

    public function test_a_cron_more_frequent_than_hourly_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '* * * * *',
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'cron_too_frequent');
    }

    public function test_an_invalid_cron_and_an_unknown_container_are_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $invalidCron = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => 'every day',
        ]);
        $this->assertSame(422, $invalidCron->getStatusCode(), (string) $invalidCron->getContent());
        $invalidCron->assertJsonPath('problems.0.code', 'invalid_cron');

        $impossibleDate = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 31 2 *',
        ]);
        $this->assertSame(422, $impossibleDate->getStatusCode(), (string) $impossibleDate->getContent());
        $impossibleDate->assertJsonPath('problems.0.code', 'invalid_cron');

        $unknownContainer = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => 'no-such-store',
            'cron' => '0 3 * * *',
        ]);
        $this->assertSame(422, $unknownContainer->getStatusCode(), (string) $unknownContainer->getContent());
        $unknownContainer->assertJsonPath('problems.0.code', 'container_not_found');
    }

    /** A manual backup refuses the same selection: an empty run would count as completed and rotate a real one out. */
    public function test_a_schedule_selecting_neither_files_nor_databases_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
            'files' => false,
            'databases' => false,
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'nothing_to_back_up');
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_a_backup_naming_an_unknown_container_is_refused_like_the_schedule(): void
    {
        $user = $this->classicUser();

        $response = $this->postJson("/api/projects/{$user->username}/backups", ['container' => 'no-such-store']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'container');
        $response->assertJsonPath('problems.0.code', 'container_not_found');
        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_a_backup_naming_no_container_goes_to_the_default_one(): void
    {
        $user = $this->classicUser();
        $this->localContainer();
        $default = $this->localContainer();
        $default->makeDefault();

        $response = $this->postJson("/api/projects/{$user->username}/backups", []);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($default->id, BackupRecord::query()->sole()->container_id);
    }

    public function test_a_backup_naming_no_container_on_a_host_without_a_default_is_refused(): void
    {
        $user = $this->classicUser();

        $response = $this->postJson("/api/projects/{$user->username}/backups", ['container' => null]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'container');
        $response->assertJsonPath('problems.0.code', 'no_default_container');
        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_a_new_schedule_naming_no_container_uses_the_default_one(): void
    {
        $user = $this->classicUser();
        $this->localContainer();
        $default = $this->localContainer();
        $default->makeDefault();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", ['cron' => '0 3 * * *']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($default->id, BackupSchedule::query()->sole()->container_id);
    }

    public function test_a_schedule_change_naming_no_container_keeps_its_store(): void
    {
        $user = $this->classicUser();
        $current = $this->localContainer();
        $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $current->id,
            'cron' => '0 3 * * *',
        ])->assertOk();

        $this->putJson("/api/projects/{$user->username}/backup-schedule", ['cron' => '0 4 * * *'])->assertOk();
        $this->assertSame($current->id, BackupSchedule::query()->sole()->container_id);

        $this->localContainer()->makeDefault();
        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", ['cron' => '0 5 * * *']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $schedule = BackupSchedule::query()->sole();
        $this->assertSame($current->id, $schedule->container_id);
        $this->assertSame('0 5 * * *', $schedule->cron);
    }

    public function test_a_new_schedule_naming_no_container_on_a_host_without_a_default_is_refused(): void
    {
        $user = $this->classicUser();

        $response = $this->putJson("/api/projects/{$user->username}/backup-schedule", ['cron' => '0 3 * * *']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'no_default_container');
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_deleting_a_schedule_is_idempotent(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
        ])->assertStatus(200);

        $this->deleteJson("/api/projects/{$user->username}/backup-schedule")->assertStatus(204);
        $this->deleteJson("/api/projects/{$user->username}/backup-schedule")->assertStatus(204);
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_deleting_a_container_used_by_a_schedule_is_refused(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $this->putJson("/api/projects/{$user->username}/backup-schedule", [
            'container' => (string) $container->id,
            'cron' => '0 3 * * *',
        ])->assertStatus(200);

        $response = $this->deleteJson("/api/backup-containers/{$container->id}");

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', 'container_in_use');
    }

    public function test_backup_retention_never_deletes_a_manual_backup(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $schedule = new BackupSchedule();
        $schedule->user_id = $user->id;
        $schedule->container_id = $container->id;
        $schedule->cron = '0 3 * * *';
        $schedule->keep_last = 2;
        $schedule->save();

        $manual = $this->completedBackup($user, $container, 'manual');
        for ($i = 0; $i < 3; $i++) {
            $this->completedBackup($user, $container, 'scheduled');
        }

        app(\App\Lib\Project\BackupRetention::class)->prune(BackupRecord::query()->where('kind', 'scheduled')->firstOrFail());

        Queue::assertPushed(DeleteBackup::class, 1);
        $this->assertNotNull($manual->fresh());
    }

    public function test_a_delete_backup_retention_starts_keeps_its_task_id(): void
    {
        $user = $this->classicUser();
        $container = $this->localContainer();
        $schedule = new BackupSchedule();
        $schedule->user_id = $user->id;
        $schedule->container_id = $container->id;
        $schedule->cron = '0 3 * * *';
        $schedule->keep_last = 1;
        $schedule->save();
        $older = $this->completedBackup($user, $container, 'scheduled');
        $newer = $this->completedBackup($user, $container, 'scheduled');

        app(\App\Lib\Project\BackupRetention::class)->prune($newer);

        $status = $older->fresh()->async_status;
        $this->assertSame($this->taskOf(DeleteBackup::class), $status['delete_task_id'] ?? null);
        $this->assertSame($status['delete_task_id'], $status['task_id'] ?? null);
    }

    /** @param class-string $jobType */
    private function taskOf(string $jobType): int
    {
        return (int) Task::query()->where('job_type', $jobType)->latest('id')->value('id');
    }

    private function classicUser(): User
    {
        return $this->makeUser('cl' . bin2hex(random_bytes(4)), ['template' => 'default']);
    }

    private function busyUser(string $flag): User
    {
        return $this->makeUser('bu' . bin2hex(random_bytes(4)), [
            'template' => 'default',
            'async_status' => [$flag => 'running'],
        ]);
    }

    /** A staging copy or push runs as the destination's task, naming its source in the details. */
    private function copyReadingFrom(User $source, string $jobType): Task
    {
        $task = Task::start(jobType: $jobType, queue: 'default', username: 'dest' . bin2hex(random_bytes(4)), details: [
            'source' => $source->username,
        ]);
        $task->markRunning();

        return $task;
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

    /** An SFTP store on a name that resolves nowhere; a loopback address would be refused before it is tried. */
    private function unreachableContainer(): BackupContainer
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => []);

        $container = new BackupContainer();
        $container->name = 'remote-' . bin2hex(random_bytes(4));
        $container->driver = 'sftp';
        $container->location = '/backups';
        $container->credentials = ['host' => 'store.invalid', 'port' => 1, 'username' => 'backup'];
        $container->save();

        return $container;
    }

    private function completedBackup(User $user, BackupContainer $container, string $kind = 'manual'): BackupRecord
    {
        $backup = BackupRecord::prepare($user, $container, $kind === 'scheduled' ? 'schedule' : 'api', kind: $kind);
        $backup->setBackupStatus('completed');
        $backup->save();

        return $this->withHomeItem($backup);
    }

    private function withHomeItem(BackupRecord $backup): BackupRecord
    {
        $key = $backup->username . '/' . $backup->id . '/home.tar.gz';
        $path = $this->storageRoot . '/' . $key;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'stub-home');

        $item = new BackupItem();
        $item->backup_id = $backup->id;
        $item->remote_path = $key;
        $item->size_bytes = strlen('stub-home');
        $item->details = ['type' => 'files', 'name' => 'home', 'scope' => 'home', 'sha256' => hash('sha256', 'stub-home')];
        $item->save();

        return $backup->fresh(['container', 'items']);
    }
}
