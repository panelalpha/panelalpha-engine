<?php

namespace Tests\Integration\Backup;

use App\Exceptions\NotFoundException;
use App\Lib\Backup\KeptBackupRetention;
use App\Lib\Project\BackupRetention;
use App\Lib\Project\ProjectDeleter;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\BackupSchedule;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * pae backup:kept:list, :show, :delete and :prune, `project:delete --keep-backups`, and what a project created
 * again under a kept backup's name sees of it on the command line and in its schedule's retention.
 */
class KeptBackupCommandsTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        LocalRoot::answerLocally();
        Setting::setRuntimeSettings([KeptBackupRetention::setting()->name() => null]);
        config(['env.DELETED_PROJECT_BACKUP_DAYS' => 30]);
        Carbon::setTestNow('2026-11-30 12:00:00');
        $this->root = sys_get_temp_dir().'/pa-kept-cli-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        Setting::clearRuntimeSettings();
        Carbon::setTestNow();
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_list_and_show_name_the_deleted_project_and_when_it_expires(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');

        $this->assertSame(0, Artisan::call('backup:kept:list'));
        $listed = Artisan::output();
        $this->assertStringContainsString('shop', $listed);
        $this->assertStringContainsString('2026-12-20 10:00:00', $listed);
        $this->artisan('backup:kept:list --project=blog')
            ->expectsOutputToContain('No backups kept from deleted projects.')
            ->assertExitCode(0);
        $this->artisan("backup:kept:show {$kept->id}")
            ->expectsOutputToContain('Project:     shop (deleted)')
            ->expectsOutputToContain('Expires:     2026-12-20 10:00:00')
            ->expectsOutputToContain("shop/{$kept->id}/home.tar.gz")
            ->assertExitCode(0);
    }

    public function test_show_and_delete_refuse_a_backup_that_still_has_its_project(): void
    {
        $attached = $this->attached($this->makeUser('live'));

        foreach (['backup:kept:show' => [], 'backup:kept:delete' => ['--force' => true]] as $command => $options) {
            try {
                Artisan::call($command, ['backup' => (string) $attached->id] + $options);
                $this->fail("{$command} found a backup that still has its project.");
            } catch (NotFoundException $e) {
                $this->assertSame("Kept backup '{$attached->id}' not found.", $e->getMessage());
            }
        }

        $this->assertNotNull(BackupRecord::query()->find($attached->id));
    }

    public function test_delete_removes_the_row_and_its_files(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');

        $this->artisan("backup:kept:delete --no-interaction {$kept->id}")
            ->expectsOutputToContain('pass --force')
            ->assertExitCode(1);
        $this->assertFileExists($this->objectOf($kept));

        $this->artisan("backup:kept:delete {$kept->id} --force")
            ->expectsOutputToContain("Backup {$kept->id} deleted.")
            ->assertExitCode(0);

        $this->assertNull(BackupRecord::query()->find($kept->id));
        $this->assertDirectoryDoesNotExist(dirname($this->objectOf($kept)));
    }

    public function test_prune_deletes_what_is_past_the_retention_counted_from_the_delete(): void
    {
        $old = $this->kept('shop', '2026-10-30 11:00:00');
        $recent = $this->kept('blog', '2026-11-29 12:00:00');
        $attached = $this->attached($this->makeUser('live'), '2026-01-01 00:00:00');

        $this->artisan('backup:kept:prune')
            ->expectsOutputToContain("Deleted backup {$old->id} of 'shop'.")
            ->expectsOutputToContain('Deleted 1 kept backup(s) older than 30 day(s).')
            ->assertExitCode(0);

        $this->assertNull(BackupRecord::query()->find($old->id));
        $this->assertNotNull(BackupRecord::query()->find($recent->id));
        $this->assertNotNull(BackupRecord::query()->find($attached->id), 'a live project\'s backups are never pruned here');
    }

    public function test_a_changed_retention_applies_to_backups_kept_before_it(): void
    {
        $kept = $this->kept('shop', '2026-11-25 12:00:00');

        $this->artisan('backup:kept:prune')->expectsOutputToContain('Deleted 0 kept backup(s)')->assertExitCode(0);
        $this->assertNotNull(BackupRecord::query()->find($kept->id));

        KeptBackupRetention::set(3);
        $this->artisan('backup:kept:prune')->expectsOutputToContain('Deleted 1 kept backup(s) older than 3 day(s).')->assertExitCode(0);

        $this->assertNull(BackupRecord::query()->find($kept->id));
    }

    public function test_zero_days_keeps_them_until_they_are_deleted(): void
    {
        KeptBackupRetention::set(0);
        $kept = $this->kept('shop', '2020-01-01 00:00:00');

        $this->artisan('backup:kept:prune')->expectsOutputToContain('stay until they are deleted')->assertExitCode(0);

        $this->assertNotNull(BackupRecord::query()->find($kept->id));
        $this->assertNull(KeptBackupRetention::expiresAt($kept->project_deleted_at));
    }

    public function test_a_store_that_refuses_keeps_its_backup_and_the_run_fails(): void
    {
        $kept = $this->kept('shop', '2026-01-01 00:00:00');
        $client = $this->root.'/pa-root';
        file_put_contents($client, "#!/bin/sh\necho 'Operation not permitted' >&2\nexit 1\n");
        chmod($client, 0755);
        LocalRoot::answerWith($client);

        $this->artisan('backup:kept:prune')->expectsOutputToContain('1 failed.')->assertExitCode(1);

        $this->assertSame('failed', BackupRecord::query()->find($kept->id)?->deleteStatus());
    }

    public function test_a_project_created_again_under_the_name_sees_none_of_them(): void
    {
        Queue::fake();
        $kept = $this->kept('shop', '2026-11-20 10:00:00', 'scheduled');
        $again = $this->makeUser('shop');
        $container = BackupContainer::query()->firstOrFail();
        BackupSchedule::query()->forceCreate([
            'user_id' => $again->id, 'container_id' => $container->id, 'cron' => '0 3 * * *', 'keep_last' => 1, 'enabled' => true,
        ]);
        $own = $this->attached($again, null, 'scheduled');

        $this->assertSame(0, Artisan::call('project:backup:list', ['project' => 'shop']));
        $listed = Artisan::output();
        $this->assertMatchesRegularExpression('/\|\s*'.$own->id.'\s*\|/', $listed);
        $this->assertDoesNotMatchRegularExpression('/\|\s*'.$kept->id.'\s*\|/', $listed);
        $this->artisan("project:backup:show shop {$kept->id}")->expectsOutputToContain('not found')->assertExitCode(1);
        $this->artisan("project:backup:delete shop {$kept->id} --force")->expectsOutputToContain('not found')->assertExitCode(1);

        (new BackupRetention)->prune($own);

        $this->assertNull(BackupRecord::query()->find($kept->id)?->deleteStatus(), 'the new project\'s retention leaves it alone');
        Queue::assertNothingPushed();
    }

    public function test_project_delete_passes_keep_backups_and_names_what_it_kept(): void
    {
        $this->makeUser('shop');
        $asked = new \ArrayObject;
        $this->app->instance(ProjectDeleter::class, new class($asked) extends ProjectDeleter
        {
            public function __construct(private readonly \ArrayObject $asked) {}

            public function delete(User $user, bool $keepBackups = false): array
            {
                $this->asked[] = $keepBackups;
                $user->delete();

                return [7, 9];
            }
        });

        $this->artisan('project:delete shop --keep-backups --force')
            ->expectsOutputToContain('Project `shop` deleted.')
            ->expectsOutputToContain('Kept backups: 7, 9 (pae backup:kept:list).')
            ->assertExitCode(0);

        $this->assertSame([true], $asked->getArrayCopy());
    }

    public function test_a_store_holding_a_kept_backup_can_still_be_deleted(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');
        $container = BackupContainer::query()->firstOrFail();

        $this->artisan("backup:container:delete --no-interaction {$container->id} --delete-backups --force")
            ->expectsOutputToContain('Backup container deleted successfully.')
            ->assertExitCode(0);

        $this->assertNull(BackupRecord::query()->find($kept->id));
        $this->assertNull($container->fresh());
    }

    private function kept(string $username, string $deletedAt, string $kind = 'manual'): BackupRecord
    {
        $backup = $this->backupRow(null, $username, $kind);
        $backup->forceFill([
            'project_deleted_at' => Carbon::parse($deletedAt, 'UTC'),
            'project_kind' => 'php_hosting',
            'mysql_prefix' => $username.'_',
            'deleted_project' => ['version' => 1],
        ])->save();

        return $backup->fresh(['container', 'items']) ?? $backup;
    }

    private function attached(User $user, ?string $createdAt = null, string $kind = 'manual'): BackupRecord
    {
        $backup = $this->backupRow($user->id, $user->username, $kind);
        if ($createdAt !== null) {
            $backup->forceFill(['created_at' => Carbon::parse($createdAt, 'UTC')])->save();
        }

        return $backup;
    }

    private function backupRow(?int $userId, string $username, string $kind): BackupRecord
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => $this->root, 'credentials' => null],
        );
        $backup = BackupRecord::query()->forceCreate([
            'user_id' => $userId,
            'username' => $username,
            'container_id' => $container->id,
            'kind' => $kind,
            'async_status' => ['backup' => 'completed'],
        ]);
        $path = "{$username}/{$backup->id}/home.tar.gz";
        mkdir($this->root.'/'.dirname($path), 0777, true);
        file_put_contents($this->root.'/'.$path, 'archive');
        BackupItem::query()->create([
            'backup_id' => $backup->id,
            'remote_path' => $path,
            'size_bytes' => 7,
            'details' => ['type' => 'files', 'sha256' => hash('sha256', 'archive')],
        ]);

        return $backup;
    }

    private function objectOf(BackupRecord $backup): string
    {
        return "{$this->root}/{$backup->username}/{$backup->id}/home.tar.gz";
    }
}
