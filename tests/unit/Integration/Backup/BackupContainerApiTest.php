<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\DeleteBackupContainer;
use App\Jobs\RestoreBackup;
use App\Lib\Http\OutboundUrl;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupSchedule;
use App\Models\Task;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `/api/backup-containers`: plain storage records, so every endpoint but
 * `test` runs against the database alone.
 */
class BackupContainerApiTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    private function container(string $name, string $driver = 'local', ?array $credentials = null): BackupContainer
    {
        return BackupContainer::create(['name' => $name, 'driver' => $driver, 'location' => "/opt/panelalpha/backups/{$name}", 'credentials' => $credentials]);
    }

    /**
     * Creates of one name sent together can all pass the unique rule before any inserts; the loser gets a 422, not a
     * 500 from the unique index. Here the other create inserts right after this one's check.
     */
    public function test_a_name_another_create_takes_after_the_check_is_refused_with_422(): void
    {
        $inserted = false;
        DB::listen(function (QueryExecuted $query) use (&$inserted): void {
            if ($inserted || ! str_contains($query->sql, 'from "backup_containers"') || ! in_array('race', $query->bindings, true)) {
                return;
            }
            $inserted = true;
            $this->container('race');
        });

        $this->postJson('/api/backup-containers', ['name' => 'race', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/race-two'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertTrue($inserted, 'the other create ran in the window');
        $this->assertSame(['/opt/panelalpha/backups/race'], BackupContainer::query()->where('name', 'race')->pluck('location')->all());
    }

    public function test_a_rename_to_a_name_another_request_takes_after_the_check_is_refused_with_422(): void
    {
        $mine = $this->container('mine');
        $inserted = false;
        DB::listen(function (QueryExecuted $query) use (&$inserted): void {
            if ($inserted || ! str_contains($query->sql, 'from "backup_containers"') || ! in_array('race', $query->bindings, true)) {
                return;
            }
            $inserted = true;
            $this->container('race');
        });

        $this->putJson("/api/backup-containers/{$mine->id}", ['name' => 'race'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->assertTrue($inserted, 'the other request ran in the window');
        $this->assertSame('mine', $mine->fresh()?->name);
    }

    public function test_a_port_that_is_no_port_is_refused_and_nothing_is_stored(): void
    {
        foreach (['abc', '0', '70000', '21a', -1, 1.5] as $port) {
            $this->postJson('/api/backup-containers', [
                'name' => 'ftp-box',
                'driver' => 'ftp',
                'location' => 'backups',
                'credentials' => ['host' => 'ftp.example.test', 'username' => 'u', 'port' => $port],
            ])->assertUnprocessable()->assertJsonValidationErrors(['credentials.port']);
        }
        $this->assertSame(0, BackupContainer::query()->count());

        $this->postJson('/api/backup-containers', [
            'name' => 'ftp-box',
            'driver' => 'ftp',
            'location' => 'backups',
            'credentials' => ['host' => 'ftp.example.test', 'username' => 'u', 'port' => '2121'],
        ])->assertCreated();
    }

    public function test_the_list_is_ordered_by_name_and_never_shows_credentials(): void
    {
        $this->container('zeta', 'sftp', ['host' => 'h', 'username' => 'u', 'password' => 'secret']);
        $this->container('alpha');

        $response = $this->getJson('/api/backup-containers')->assertOk();

        $this->assertSame(['alpha', 'zeta'], array_column($response->json('data'), 'name'));
        $this->assertSame([false, true], array_column($response->json('data'), 'has_credentials'));
        $this->assertStringNotContainsString('secret', (string) $response->getContent());
    }

    public function test_the_list_says_which_store_a_caller_that_names_none_gets(): void
    {
        $first = $this->postJson('/api/backup-containers', ['name' => 'local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local'])
            ->assertCreated()
            ->assertJsonPath('data.default', true)
            ->json('data.id');
        $second = $this->postJson('/api/backup-containers', ['name' => 's3-main', 'driver' => 's3', 'location' => 'bucket', 'credentials' => ['access_key_id' => 'K', 'secret_access_key' => 'S']])
            ->assertCreated()
            ->assertJsonPath('data.default', false)
            ->json('data.id');

        $this->assertSame([true, false], array_column($this->getJson('/api/backup-containers')->assertOk()->json('data'), 'default'));

        $this->putJson("/api/backup-containers/{$second}", ['default' => true])
            ->assertOk()
            ->assertJsonPath('data.default', true);

        $this->assertFalse(BackupContainer::findOrFail($first)->is_default);
        $this->assertTrue(BackupContainer::findOrFail($second)->is_default);
    }

    public function test_a_default_sent_as_one_makes_the_store_the_default(): void
    {
        $first = $this->container('local');
        $first->makeDefault();
        $second = $this->container('other');

        foreach ([1, '1', 'true'] as $value) {
            $first->makeDefault();

            $this->putJson("/api/backup-containers/{$second->id}", ['default' => $value])
                ->assertOk()
                ->assertJsonPath('data.default', true);

            $this->assertTrue($second->fresh()->is_default, var_export($value, true));
            $this->assertFalse($first->fresh()->is_default, var_export($value, true));
        }
    }

    public function test_the_store_that_is_the_default_cannot_be_unset(): void
    {
        $default = $this->container('local');
        $default->makeDefault();
        $other = $this->container('other');

        $this->putJson("/api/backup-containers/{$default->id}", ['default' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('default');

        $this->putJson("/api/backup-containers/{$other->id}", ['default' => false])->assertOk();

        $this->assertTrue($default->fresh()->is_default);
        $this->assertFalse($other->fresh()->is_default);
    }

    public function test_a_missing_container_is_a_404(): void
    {
        $this->getJson('/api/backup-containers/404')->assertNotFound();
        $this->putJson('/api/backup-containers/404', ['name' => 'x'])->assertNotFound();
        $this->deleteJson('/api/backup-containers/404')->assertNotFound();
    }

    public function test_a_local_container_is_created_without_credentials(): void
    {
        $this->postJson('/api/backup-containers', ['name' => 'disk', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/disk'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'disk')
            ->assertJsonPath('data.has_credentials', false);

        $this->assertNull(BackupContainer::query()->where('name', 'disk')->firstOrFail()->credentials);
    }

    public function test_a_local_location_in_the_engine_directory_is_refused_on_create_and_update(): void
    {
        $box = $this->container('box');
        $inside = '/opt/panelalpha/shared-hosting/backups';

        $this->postJson('/api/backup-containers', ['name' => 'disk', 'driver' => 'local', 'location' => $inside])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');
        $this->putJson("/api/backup-containers/{$box->id}", ['location' => $inside])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

        $this->assertNull(BackupContainer::query()->where('name', 'disk')->first());
        $this->assertSame('/opt/panelalpha/backups/box', $box->fresh()->location);
    }

    public function test_a_failing_store_test_names_what_failed_without_its_credentials(): void
    {
        $box = BackupContainer::create(['name' => 'bucket', 'driver' => 's3', 'location' => 'my-bucket', 'credentials' => [
            'access_key_id' => 'AKIAIOSFODNN7EXAMPLE',
            'secret_access_key' => 'wJalrXUtnFEMI-K7MDENG',
            'endpoint' => 'http://store.invalid:1',
            'use_path_style_endpoint' => true,
        ]]);
        OutboundUrl::setResolverForTests(static fn (): array => []);

        try {
            $response = $this->postJson("/api/backup-containers/{$box->id}/test")->assertUnprocessable();
        } finally {
            OutboundUrl::setResolverForTests(null);
        }

        $this->assertStringContainsString('http://store.invalid:1/my-bucket/', (string) $response->json('message'));
        $this->assertStringNotContainsString('wJalrXUtnFEMI-K7MDENG', (string) $response->getContent());
    }

    public function test_switching_to_local_drops_the_credentials(): void
    {
        $box = $this->container('box', 'sftp', ['host' => 'h', 'username' => 'u']);

        $this->putJson("/api/backup-containers/{$box->id}", ['driver' => 'local', 'location' => '/opt/panelalpha/backups/box'])
            ->assertOk()
            ->assertJsonPath('data.driver', 'local')
            ->assertJsonPath('data.has_credentials', false);

        $this->assertNull($box->fresh()->credentials);
    }

    public function test_an_empty_container_is_deleted_at_once(): void
    {
        $box = $this->container('box');

        $this->deleteJson("/api/backup-containers/{$box->id}")->assertOk()->assertJsonPath('data.name', 'box');

        $this->assertNull(BackupContainer::query()->find($box->id));
    }

    public function test_a_container_with_backups_is_kept_unless_they_are_deleted_too(): void
    {
        Queue::fake();
        $box = $this->container('box');
        $user = $this->makeUser('alice');
        BackupRecord::create(['user_id' => $user->id, 'username' => 'alice', 'container_id' => $box->id]);

        $this->deleteJson("/api/backup-containers/{$box->id}")
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'Cannot delete backup container while it holds 1 backup. Pass delete_backups to remove them with the container.',
                'code' => 'container_has_backups',
            ]);
        Queue::assertNothingPushed();

        $this->deleteJson("/api/backup-containers/{$box->id}?delete_backups=1")
            ->assertStatus(202)
            ->assertJsonPath('data.name', 'box')
            ->assertJsonStructure(['data', 'task_id']);
        Queue::assertPushed(DeleteBackupContainer::class, fn (DeleteBackupContainer $job): bool => $job->containerId === $box->id);

        $this->assertNotNull(BackupContainer::query()->find($box->id), 'the job deletes it, not the request');
    }

    /**
     * Deleting a store while a backup writes into it deleted the record under the run, which then crashed on
     * `Attempt to read property "id" on null`. The store is kept until the backup or restore has finished.
     */
    public function test_a_container_a_backup_or_restore_is_using_is_kept(): void
    {
        Queue::fake();
        $box = $this->container('box');
        foreach (['backup' => CreateBackup::class, 'restore' => RestoreBackup::class] as $operation => $job) {
            $user = $this->makeUser("u{$operation}");
            $record = BackupRecord::create(['user_id' => $user->id, 'username' => $user->username, 'container_id' => $box->id]);
            $operation === 'backup' ? $record->setBackupStatus('running') : $record->setRestoreStatus('running');
            $record->save();
            $task = Task::start(jobType: $job, queue: 'default', username: $user->username, details: ['backup_id' => $record->id]);

            $this->deleteJson("/api/backup-containers/{$box->id}?delete_backups=1")
                ->assertStatus(409)
                ->assertExactJson([
                    'message' => "Cannot delete backup container while a backup or restore is using it: {$user->username} (backup {$record->id}). Try again when it has finished.",
                    'code' => 'container_in_use',
                ]);
            $this->artisan("backup:container:delete {$box->id} --delete-backups --force")->assertExitCode(1);
            Queue::assertNothingPushed();

            $task->markFailed(new \RuntimeException('done'));
        }

        $this->deleteJson("/api/backup-containers/{$box->id}?delete_backups=1")->assertStatus(202);
    }

    /** A status a run that died left behind holds nothing: no backup task and no deploy lock is left for its project. */
    public function test_a_backup_left_running_by_a_run_that_died_does_not_keep_the_container(): void
    {
        Queue::fake();
        $box = $this->container('box');
        $user = $this->makeUser('alice');
        $record = BackupRecord::create(['user_id' => $user->id, 'username' => 'alice', 'container_id' => $box->id]);
        $record->setBackupStatus('running');
        $record->save();

        $this->deleteJson("/api/backup-containers/{$box->id}?delete_backups=1")->assertStatus(202);
    }

    /** Nothing is moved, so a store that holds backups would lose every one of them. */
    public function test_a_container_with_backups_keeps_its_location_and_driver(): void
    {
        $box = $this->container('box');
        $user = $this->makeUser('alice');
        BackupRecord::create(['user_id' => $user->id, 'username' => 'alice', 'container_id' => $box->id]);

        foreach ([['location' => '/opt/panelalpha/moved'], ['driver' => 's3', 'credentials' => ['access_key_id' => 'K', 'secret_access_key' => 'S']]] as $change) {
            $this->putJson("/api/backup-containers/{$box->id}", $change)
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'container_has_backups')
                ->assertJsonPath('message', 'Cannot change the driver or location of a backup container while it holds 1 backup: they would stay where they are and no longer be found. Delete them first, or create another container.');
        }
        $this->assertSame('/opt/panelalpha/backups/box', $box->fresh()->location);
        $this->assertSame('local', $box->fresh()->driver);

        $this->putJson("/api/backup-containers/{$box->id}", ['name' => 'renamed', 'location' => '/opt/panelalpha/backups/box/'])->assertOk();
    }

    public function test_an_enabled_schedule_keeps_the_container_and_names_its_projects(): void
    {
        $box = $this->container('box');
        foreach (['alice', 'bob'] as $name) {
            $user = $this->makeUser($name);
            BackupSchedule::create(['user_id' => $user->id, 'container_id' => $box->id, 'cron' => '0 3 * * *']);
        }

        $this->deleteJson("/api/backup-containers/{$box->id}")
            ->assertStatus(409)
            ->assertExactJson([
                'message' => "Cannot delete backup container while a project's automatic backup schedule uses it: alice, bob. Disable or delete those schedules first.",
                'code' => 'container_in_use',
            ]);

        $this->assertNotNull($box->fresh());
        $this->assertSame(2, BackupSchedule::query()->count());
    }

    public function test_a_disabled_schedule_does_not_hold_the_container_and_goes_with_it(): void
    {
        $box = $this->container('box');
        $user = $this->makeUser('alice');
        BackupSchedule::create(['user_id' => $user->id, 'container_id' => $box->id, 'cron' => '0 3 * * *', 'enabled' => false]);

        $this->deleteJson("/api/backup-containers/{$box->id}")->assertOk()->assertJsonPath('data.name', 'box');

        $this->assertNull(BackupContainer::query()->find($box->id));
        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_a_delete_of_a_container_whose_location_is_not_a_directory_still_answers(): void
    {
        $location = tempnam(sys_get_temp_dir(), 'pa-fe33-store');
        $this->assertIsString($location);
        $box = BackupContainer::create(['name' => 'file', 'driver' => 'local', 'location' => $location, 'credentials' => null]);

        $this->deleteJson("/api/backup-containers/{$box->id}")->assertOk()->assertJsonPath('data.name', 'file');

        $this->assertNull(BackupContainer::query()->find($box->id));
        $this->assertFileExists($location);
        @unlink($location);
    }
}
