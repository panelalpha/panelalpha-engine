<?php

namespace Tests\Integration\Backup;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Http\Middleware\Authenticate;
use App\Integrations\Storage\ReadOnlyStorage;
use App\Jobs\CreateBackup;
use App\Jobs\CreateTemplate;
use App\Jobs\DeleteBackup;
use App\Jobs\DeleteBackupContainer;
use App\Jobs\DeleteTemplate;
use App\Lib\Backup\KeptBackupRetention;
use App\Lib\Backup\StorageProbe;
use App\Lib\Backup\StoredBackupRemoval;
use App\Lib\Backup\Template\TemplateCreation;
use App\Lib\Backup\Template\TemplateRemoval;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Host\ApiFeatures;
use App\Lib\Project\BackupRetention;
use App\Lib\Project\ProjectDeleter;
use App\Lib\Task\ProcessTreeKiller;
use App\Lib\Task\TaskCanceller;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\BackupSchedule;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/** Every call and job that would write into a read-only backup store, or delete from it, is refused and leaves its folder as it was. */
class BackupContainerReadOnlyTest extends TestCase
{
    use InMemoryDatabase;
    use MockeryPHPUnitIntegration;

    private string $root = '';

    private string $username = '';

    private BackupContainer $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        Setting::setRuntimeSettings([KeptBackupRetention::setting()->name() => null]);
        config(['env.DELETED_PROJECT_BACKUP_DAYS' => 30]);
        $this->username = 'ro'.bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir().'/pa-read-only-store-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/templates/starter', 0775, true);
        file_put_contents($this->root.'/templates/starter/manifest.json', '{}');
        file_put_contents($this->root.'/templates/starter/files.tar.gz', 'files');
        $this->store = BackupContainer::create(['name' => 'attached', 'driver' => 'local', 'location' => $this->root, 'credentials' => null, 'read_only' => true]);
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        Setting::clearRuntimeSettings();
        DeployLogger::deleteUserLogs($this->username);
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_container_is_created_read_only_and_shows_it(): void
    {
        $response = $this->postJson('/api/backup-containers', ['name' => 'panel-a', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/panel-a', 'read_only' => true]);

        $response->assertCreated()->assertJsonPath('data.read_only', true)->assertJsonPath('data.default', false);
        $this->assertTrue(BackupContainer::findOrFail($response->json('data.id'))->read_only);
        $this->assertSame([true, true], array_column($this->getJson('/api/backup-containers')->json('data'), 'read_only'));
    }

    public function test_a_container_is_writable_unless_it_says_otherwise(): void
    {
        $this->postJson('/api/backup-containers', ['name' => 'plain', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/plain'])
            ->assertCreated()
            ->assertJsonPath('data.read_only', false)
            ->assertJsonPath('data.default', true);
    }

    public function test_read_only_is_a_boolean(): void
    {
        $this->postJson('/api/backup-containers', ['name' => 'plain', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/plain', 'read_only' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('read_only');
    }

    public function test_an_update_turns_read_only_on_and_off_and_another_update_keeps_it(): void
    {
        $container = BackupContainer::create(['name' => 'plain', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/plain', 'credentials' => null]);

        $this->putJson("/api/backup-containers/{$container->id}", ['read_only' => true])->assertOk()->assertJsonPath('data.read_only', true);
        $this->putJson("/api/backup-containers/{$container->id}", ['name' => 'renamed'])->assertOk()->assertJsonPath('data.read_only', true);
        $this->putJson("/api/backup-containers/{$container->id}", ['read_only' => false])->assertOk()->assertJsonPath('data.read_only', false);
    }

    public function test_a_read_only_container_is_never_the_default_one(): void
    {
        $this->assertNull(BackupContainer::defaultContainer(), 'the first store on the host is read-only');

        $this->assertReadOnly($this->putJson("/api/backup-containers/{$this->store->id}", ['default' => true]));
        $this->assertFalse($this->store->fresh()->is_default);

        try {
            $this->store->makeDefault();
            $this->fail('A read-only store became the default one.');
        } catch (BackupContainerReadOnlyException $e) {
            $this->assertStringContainsString('it cannot be the default container', $e->getMessage());
        }

        $persisted = $this->persisted();
        $this->putJson("/api/backup-containers/{$persisted->id}", ['default' => true, 'read_only' => false])
            ->assertOk()
            ->assertJsonPath('data.default', true)
            ->assertJsonPath('data.read_only', false);
    }

    public function test_the_default_container_cannot_be_made_read_only(): void
    {
        $default = BackupContainer::create(['name' => 'local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local', 'credentials' => null]);
        $default->makeDefault();

        $response = $this->putJson("/api/backup-containers/{$default->id}", ['read_only' => true]);

        $response->assertStatus(409)->assertJsonPath('problems.0.code', 'container_is_default')->assertJsonPath('problems.0.field', 'read_only');
        $this->assertFalse($default->fresh()->read_only);
    }

    public function test_the_default_flag_passes_over_read_only_containers_when_the_default_one_is_deleted(): void
    {
        $default = BackupContainer::create(['name' => 'local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local', 'credentials' => null]);
        $default->makeDefault();
        $next = BackupContainer::create(['name' => 'next', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/next', 'credentials' => null]);

        $this->deleteJson("/api/backup-containers/{$default->id}")->assertOk();

        $this->assertFalse($this->store->fresh()->is_default, 'the oldest one left is read-only');
        $this->assertTrue($next->fresh()->is_default);
    }

    public function test_a_backup_into_it_is_refused_and_leaves_no_row(): void
    {
        $this->project();
        $before = $this->tree();

        $response = $this->postJson("/api/projects/{$this->username}/backups", ['container' => 'attached']);

        $this->assertReadOnly($response);
        $this->assertSame(0, BackupRecord::query()->count());
        Queue::assertNothingPushed();
        $this->assertSame($before, $this->tree());
    }

    public function test_a_backup_job_that_finds_it_read_only_fails_its_row_and_writes_nothing(): void
    {
        $this->store->update(['read_only' => false]);
        $record = BackupRecord::prepare($this->project(), $this->store, 'api');
        $task = Task::start(jobType: CreateBackup::class, queue: 'default', username: $this->username, details: ['backup_id' => $record->id]);
        $this->store->update(['read_only' => true]);
        $before = $this->tree();

        $message = $this->failureOf(fn () => (new CreateBackup($record->id))->attachTask($task)->handle());

        $this->assertStringContainsString("Backup container 'attached' is read-only", $message);
        $this->assertSame('failed', $record->refresh()->backupStatus());
        $this->assertSame($message, $record->error);
        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        $this->assertSame($before, $this->tree());
    }

    public function test_an_enabled_schedule_into_it_is_refused_and_a_disabled_one_is_stored(): void
    {
        $this->project();

        $this->assertReadOnly($this->putJson("/api/projects/{$this->username}/backup-schedule", ['container' => 'attached', 'cron' => '0 3 * * *']));
        $this->assertSame(0, BackupSchedule::query()->count());

        $this->putJson("/api/projects/{$this->username}/backup-schedule", ['container' => 'attached', 'cron' => '0 3 * * *', 'enabled' => false])->assertOk();
    }

    public function test_a_due_schedule_whose_container_is_read_only_skips_the_run_and_says_why(): void
    {
        $schedule = $this->dueSchedule($this->project());

        $this->artisan('backups:run-scheduled')
            ->expectsOutputToContain("{$this->username}: backup container 'attached' is read-only; this run is skipped, the next is at ")
            ->assertExitCode(0);

        $this->assertSame(0, BackupRecord::query()->count());
        Queue::assertNothingPushed();
        $schedule->refresh();
        $this->assertSame("Backup container 'attached' is read-only; this run was skipped.", $schedule->last_error);
        $this->assertTrue($schedule->enabled);
        $this->assertTrue($schedule->next_run_at->isFuture());
    }

    public function test_a_template_create_into_it_is_refused_at_the_call_and_in_the_task(): void
    {
        $project = $this->project();
        $before = $this->tree();

        $this->assertReadOnly($this->postJson("/api/projects/{$this->username}/templates", ['container' => 'attached', 'name' => 'shop']));
        Queue::assertNotPushed(CreateTemplate::class);

        $message = $this->failureOf(fn () => app(TemplateCreation::class)->create($project, $this->store, 'shop', null));
        $this->assertStringContainsString("template 'shop' was not written", $message);
        $this->assertSame($before, $this->tree());
    }

    public function test_a_template_delete_from_it_is_refused_at_the_call_and_in_the_task(): void
    {
        $before = $this->tree();

        $this->assertReadOnly($this->deleteJson("/api/backup-containers/{$this->store->id}/templates/starter"));
        Queue::assertNotPushed(DeleteTemplate::class);

        $message = $this->failureOf(fn () => (new DeleteTemplate($this->store->id, 'starter'))->handle());
        $this->assertStringContainsString("template 'starter' was not deleted", $message);
        $this->assertSame($before, $this->tree());

        $message = $this->failureOf(fn () => app(TemplateRemoval::class)->remove($this->store, 'starter'));
        $this->assertStringContainsString("Backup container 'attached' is read-only", $message);
    }

    public function test_its_templates_are_still_listed(): void
    {
        $response = $this->getJson("/api/backup-containers/{$this->store->id}/templates")->assertOk();

        $this->assertSame(['starter'], array_column($response->json('data'), 'name'));
    }

    public function test_a_backup_delete_is_refused_and_the_row_and_its_objects_stay_as_they_were(): void
    {
        $backup = $this->completedBackup($this->project());
        $before = $this->tree();
        $status = $backup->async_status;

        $this->assertReadOnly($this->deleteJson("/api/projects/{$this->username}/backups/{$backup->id}"));

        Queue::assertNotPushed(DeleteBackup::class);
        $this->assertSame($status, $backup->refresh()->async_status);
        $this->assertNull($backup->error);
        $this->assertSame($before, $this->tree());
    }

    public function test_a_delete_job_that_finds_the_container_read_only_keeps_the_backup(): void
    {
        $backup = $this->completedBackup($this->project());
        $backup->saveDeleteStatus('pending');
        $task = Task::start(jobType: DeleteBackup::class, queue: 'default', username: $this->username, details: ['backup_id' => $backup->id]);
        $before = $this->tree();

        $message = $this->failureOf(fn () => (new DeleteBackup($backup->id))->attachTask($task)->handle());

        $this->assertStringContainsString("backup {$backup->id} was not deleted", $message);
        $this->assertNotNull(BackupRecord::query()->find($backup->id));
        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
        $this->assertSame($before, $this->tree());
    }

    public function test_the_removal_itself_refuses_before_it_touches_the_row(): void
    {
        $backup = $this->completedBackup($this->project());
        $status = $backup->async_status;

        $this->failureOf(fn () => (new StoredBackupRemoval)->remove($backup));

        $this->assertSame($status, $backup->refresh()->async_status);
        $this->assertNull($backup->error);
    }

    public function test_a_kept_backup_in_it_is_not_deleted(): void
    {
        $kept = $this->keptBackup('gone', now()->subDays(40));
        $before = $this->tree();

        $this->assertReadOnly($this->deleteJson("/api/backups/kept/{$kept->id}"));
        Queue::assertNotPushed(DeleteBackup::class);

        $this->artisan('backup:kept:delete', ['backup' => $kept->id, '--force' => true])
            ->expectsOutputToContain("Backup container 'attached' is read-only")
            ->assertExitCode(1);

        $this->assertNotNull(BackupRecord::query()->find($kept->id));
        $this->assertSame($before, $this->tree());
    }

    public function test_the_kept_backup_prune_skips_it_and_says_so(): void
    {
        $kept = $this->keptBackup('gone', now()->subDays(40));
        $before = $this->tree();

        $this->artisan('backup:kept:prune')
            ->expectsOutput("Skipped backup {$kept->id} of 'gone': backup container 'attached' is read-only.")
            ->expectsOutput('Deleted 0 kept backup(s) older than 30 day(s), 1 skipped in a read-only container.')
            ->assertExitCode(0);

        $this->assertNotNull(BackupRecord::query()->find($kept->id));
        $this->assertNull($kept->refresh()->deleteStatus());
        $this->assertSame($before, $this->tree());
    }

    public function test_retention_leaves_the_scheduled_backups_in_it_and_names_them(): void
    {
        $user = $this->project();
        $schedule = $this->dueSchedule($user);
        $schedule->keep_last = 1;
        $schedule->save();
        $old = $this->completedBackup($user, 'scheduled');
        $old->forceFill(['created_at' => now()->subDay()])->save();
        $newest = $this->completedBackup($user, 'scheduled');

        $skipped = app(BackupRetention::class)->prune($newest);

        $this->assertSame([$old->id], array_map(static fn (BackupRecord $backup): int => $backup->id, $skipped));
        Queue::assertNotPushed(DeleteBackup::class);
        $this->assertNull($old->refresh()->deleteStatus());
    }

    public function test_retention_still_prunes_a_writable_container(): void
    {
        $this->store->update(['read_only' => false]);
        $user = $this->project();
        $schedule = $this->dueSchedule($user);
        $schedule->keep_last = 1;
        $schedule->save();
        $old = $this->completedBackup($user, 'scheduled');
        $old->forceFill(['created_at' => now()->subDay()])->save();

        $this->assertSame([], app(BackupRetention::class)->prune($this->completedBackup($user, 'scheduled')));

        Queue::assertPushed(DeleteBackup::class, 1);
        $this->assertSame('pending', $old->refresh()->deleteStatus());
    }

    public function test_a_project_delete_is_refused_before_anything_is_cancelled_or_torn_down(): void
    {
        $user = $this->project();
        $backup = $this->completedBackup($user);
        $queued = Task::start(jobType: CreateBackup::class, queue: 'default', username: $this->username);
        $before = $this->tree();
        $destroyed = new \ArrayObject;

        $message = $this->failureOf(fn () => $this->deleter($destroyed)->delete($user));

        $this->assertStringContainsString("project '{$this->username}' was not deleted, as its backup {$backup->id} there cannot be deleted", $message);
        $this->assertSame([], $destroyed->getArrayCopy());
        $this->assertSame(Task::STATUS_QUEUED, $queued->refresh()->status);
        $this->assertNotNull(User::query()->find($user->id));
        $this->assertSame($before, $this->tree());
    }

    public function test_a_project_delete_over_the_api_answers_the_refusal(): void
    {
        $this->completedBackup($this->project());

        $this->assertReadOnly($this->deleteJson("/api/projects/{$this->username}"));

        $this->assertNotNull(User::findByUsername($this->username));
    }

    public function test_the_teardown_itself_refuses_before_it_deletes_anything(): void
    {
        $user = $this->project();
        $this->completedBackup($user);

        $this->failureOf(fn () => $user->project()->destroy());

        $this->assertNotNull(User::query()->find($user->id));
    }

    public function test_keeping_the_backups_lets_the_project_go_unless_one_would_still_be_deleted(): void
    {
        $user = $this->project();
        $this->completedBackup($user);
        $destroyed = new \ArrayObject;

        $this->deleter($destroyed)->delete($user, keepBackups: true);
        $this->assertSame([$this->username], $destroyed->getArrayCopy());

        $failed = BackupRecord::prepare($user, $this->store, 'api');
        $failed->saveBackupStatus('failed', 'no room');

        $message = $this->failureOf(fn () => $this->deleter($destroyed)->delete($user, keepBackups: true));
        $this->assertStringContainsString("its backup {$failed->id} there cannot be deleted", $message);
        $this->assertSame([$this->username], $destroyed->getArrayCopy());
    }

    public function test_a_container_without_backups_is_removed_and_its_folder_stays_as_it_is(): void
    {
        mkdir($this->root.'/empty/folder', 0775, true);
        $before = $this->tree();

        $this->deleteJson("/api/backup-containers/{$this->store->id}")->assertOk();

        $this->assertNull(BackupContainer::query()->find($this->store->id));
        $this->assertSame($before, $this->tree());
    }

    public function test_a_read_only_container_whose_only_content_is_empty_folders_keeps_them(): void
    {
        exec('rm -rf '.escapeshellarg($this->root.'/templates'));
        mkdir($this->root.'/empty/folder', 0775, true);

        $this->deleteJson("/api/backup-containers/{$this->store->id}")->assertOk();

        $this->assertDirectoryExists($this->root.'/empty/folder');
    }

    public function test_a_container_that_holds_backups_is_not_removed_with_or_without_their_delete(): void
    {
        $backup = $this->completedBackup($this->project());
        $before = $this->tree();

        foreach (['', '?delete_backups=1'] as $query) {
            $response = $this->deleteJson("/api/backup-containers/{$this->store->id}{$query}");

            $this->assertReadOnly($response);
            $this->assertStringContainsString('the 1 backup it holds cannot be deleted with it', (string) $response->json('message'));
        }

        Queue::assertNotPushed(DeleteBackupContainer::class);
        $this->failureOf(fn () => (new DeleteBackupContainer($this->store->id))->handle());
        $this->assertNotNull(BackupContainer::query()->find($this->store->id));
        $this->assertNotNull(BackupRecord::query()->find($backup->id));
        $this->assertSame($before, $this->tree());
    }

    public function test_the_storage_it_hands_out_refuses_to_write_and_delete(): void
    {
        $this->completedBackup($this->project());
        $before = $this->tree();
        $storage = $this->store->fresh()->storage();

        $this->assertInstanceOf(ReadOnlyStorage::class, $storage);
        $this->failureOf(fn () => $storage->put('x/1/home.tar.gz', fopen('php://memory', 'rb+')));
        $this->failureOf(fn () => $storage->delete('templates/starter/manifest.json'));
        $this->failureOf(fn () => $storage->deletePrefix('templates'));
        $this->assertSame($before, $this->tree());
    }

    public function test_its_connection_test_writes_no_probe_and_does_not_create_a_missing_folder(): void
    {
        $before = $this->tree();

        $this->postJson("/api/backup-containers/{$this->store->id}/test")->assertOk()->assertJsonPath('data.ok', true);
        $this->assertSame($before, $this->tree());

        $missing = BackupContainer::create(['name' => 'missing', 'driver' => 'local', 'location' => $this->root.'/nowhere', 'credentials' => null, 'read_only' => true]);
        try {
            StorageProbe::check($missing);
            $this->fail('A missing folder passed the test.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Backup storage root does not exist', $e->getMessage());
        }
        $this->assertDirectoryDoesNotExist($this->root.'/nowhere');
    }

    public function test_downloads_are_still_served_from_it(): void
    {
        $backup = $this->completedBackup($this->project());
        $item = $backup->items->firstOrFail();

        $response = $this->get("/api/projects/{$this->username}/backups/{$backup->id}/items/{$item->id}/download");

        $response->assertOk();
        $this->assertSame('archive', file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_turning_read_only_off_lets_a_backup_be_queued_again(): void
    {
        $this->project();
        $persisted = $this->persisted();
        $this->assertSame(409, $this->postJson("/api/projects/{$this->username}/backups", ['container' => 'panel-a'])->getStatusCode());
        $this->putJson("/api/backup-containers/{$persisted->id}", ['read_only' => false])->assertOk();

        $this->postJson("/api/projects/{$this->username}/backups", ['container' => 'panel-a'])->assertStatus(202);

        Queue::assertPushed(CreateBackup::class, 1);
    }

    public function test_the_feature_is_announced(): void
    {
        $this->assertContains('backup_container_read_only', ApiFeatures::ALL);
    }

    private function assertReadOnly(TestResponse $response): void
    {
        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', 'backup_container_read_only');
        $response->assertJsonPath('problems.0.code', 'backup_container_read_only');
        $response->assertJsonPath('problems.0.field', 'container');
        $response->assertJsonPath('problems.0.container', 'attached');
        $this->assertStringContainsString("Backup container 'attached' is read-only", (string) $response->json('message'));
    }

    private function failureOf(callable $work): string
    {
        try {
            $work();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('Nothing was refused.');
    }

    /** A read-only store where the engine persists backups: an update over the API refuses any other local location. */
    private function persisted(): BackupContainer
    {
        return BackupContainer::create(['name' => 'panel-a', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/panel-a', 'credentials' => null, 'read_only' => true]);
    }

    private function project(): User
    {
        return User::findByUsername($this->username) ?? $this->makeUser($this->username, ['template' => 'default']);
    }

    private function completedBackup(User $user, string $kind = 'manual'): BackupRecord
    {
        $backup = BackupRecord::prepare($user, $this->store, 'api', kind: $kind);
        $backup->setBackupStatus('completed');
        $backup->save();

        return $this->withObject($backup);
    }

    private function keptBackup(string $username, \DateTimeInterface $deletedAt): BackupRecord
    {
        $backup = BackupRecord::query()->forceCreate([
            'user_id' => null,
            'username' => $username,
            'container_id' => $this->store->id,
            'async_status' => ['backup' => 'completed'],
            'project_deleted_at' => $deletedAt,
            'project_kind' => 'container',
            'mysql_prefix' => $username.'_',
            'deleted_project' => ['version' => 1],
        ]);

        return $this->withObject($backup);
    }

    private function withObject(BackupRecord $backup): BackupRecord
    {
        $key = "{$backup->username}/{$backup->id}/home.tar.gz";
        mkdir(dirname($this->root.'/'.$key), 0775, true);
        file_put_contents($this->root.'/'.$key, 'archive');
        BackupItem::query()->create([
            'backup_id' => $backup->id,
            'remote_path' => $key,
            'size_bytes' => 7,
            'details' => ['type' => 'files', 'sha256' => hash('sha256', 'archive')],
        ]);

        return $backup->fresh(['container', 'items']) ?? $backup;
    }

    private function dueSchedule(User $user): BackupSchedule
    {
        $schedule = new BackupSchedule;
        $schedule->user_id = $user->id;
        $schedule->container_id = $this->store->id;
        $schedule->cron = '0 3 * * *';
        $schedule->keep_last = 3;
        $schedule->files = true;
        $schedule->databases = true;
        $schedule->enabled = true;
        $schedule->next_run_at = now('UTC')->subMinute();
        $schedule->save();

        return $schedule;
    }

    /** @param \ArrayObject<int, string> $destroyed the projects whose teardown was reached */
    private function deleter(\ArrayObject $destroyed): ProjectDeleter
    {
        $killer = Mockery::mock(ProcessTreeKiller::class);
        $killer->shouldNotReceive('kill');

        return new class(new TaskCanceller($killer), static fn (): bool => false, $destroyed) extends ProjectDeleter
        {
            /** @param \ArrayObject<int, string> $destroyed */
            public function __construct(TaskCanceller $canceller, callable $inQueue, private \ArrayObject $destroyed)
            {
                parent::__construct($canceller, $inQueue);
            }

            protected function destroy(User $user, bool $keepBackups): array
            {
                $this->destroyed[] = $user->username;

                return [];
            }
        };
    }

    /** @return list<string> every folder and file below the store, a file with its size and content hash */
    private function tree(): array
    {
        $entries = [];
        $below = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($below as $entry) {
            $path = substr($entry->getPathname(), strlen($this->root) + 1);
            $entries[] = $entry->isDir() ? "d {$path}" : "f {$path} {$entry->getSize()} ".hash_file('sha256', $entry->getPathname());
        }
        sort($entries);

        return $entries;
    }
}
