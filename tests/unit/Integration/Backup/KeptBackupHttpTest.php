<?php

namespace Tests\Integration\Backup;

use App\Http\Controllers\UserController;
use App\Http\Middleware\Authenticate;
use App\Jobs\DeleteBackup;
use App\Jobs\RestoreBackupInto;
use App\Lib\Backup\KeptBackupRetention;
use App\Lib\Host\ApiFeatures;
use App\Lib\Project\ProjectDeleter;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * GET /backups/kept, GET and DELETE /backups/kept/{id}, and `keep_backups` on DELETE /projects/{username}.
 */
class KeptBackupHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        Setting::setRuntimeSettings([KeptBackupRetention::setting()->name() => null]);
        config(['env.DELETED_PROJECT_BACKUP_DAYS' => 30]);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_list_holds_the_kept_backups_newest_delete_first_and_filters_by_name(): void
    {
        $older = $this->kept('shop', '2026-11-01 10:00:00');
        $newer = $this->kept('blog', '2026-11-20 10:00:00');
        $attached = $this->attached($this->makeUser('live'));

        $response = $this->getJson('/api/backups/kept');

        $response->assertOk();
        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        $this->assertNotContains($attached->id, array_column($response->json('data'), 'id'));
        $response->assertJsonPath('data.0.project_username', 'blog');
        $response->assertJsonPath('data.0.project_kind', 'container');
        $response->assertJsonPath('data.0.project_deleted_at', '2026-11-20T10:00:00+00:00');
        $response->assertJsonPath('data.0.expires_at', '2026-12-20T10:00:00+00:00');
        $response->assertJsonPath('data.0.size_bytes', 7);
        $response->assertJsonPath('data.0.container.name', 'disk');
        $response->assertJsonPath('data.0.items.0.remote_path', "blog/{$newer->id}/home.tar.gz");

        $filtered = $this->getJson('/api/backups/kept?project_username=shop');
        $this->assertSame([$older->id], array_column($filtered->json('data'), 'id'));
    }

    public function test_a_bad_filter_is_refused_with_a_problem(): void
    {
        $response = $this->getJson('/api/backups/kept?project_username[]=shop');

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'project_username');
    }

    public function test_one_kept_backup_reads_back_and_one_of_a_live_project_is_not_found(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');
        $attached = $this->attached($this->makeUser('live'));

        $this->getJson("/api/backups/kept/{$kept->id}")->assertOk()->assertJsonPath('data.project_username', 'shop');
        $this->getJson("/api/backups/kept/{$attached->id}")->assertNotFound();
        $this->getJson('/api/backups/kept/999999')->assertNotFound();
        $this->getJson('/api/backups/kept/abc')->assertNotFound();
    }

    public function test_with_no_retention_a_kept_backup_does_not_expire(): void
    {
        Setting::setRuntimeSettings([KeptBackupRetention::setting()->name() => '0']);
        $kept = $this->kept('shop', '2026-11-20 10:00:00');

        $this->getJson("/api/backups/kept/{$kept->id}")->assertJsonPath('data.expires_at', null);
    }

    public function test_a_delete_is_a_task_that_names_no_project(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');
        $this->makeUser('shop');

        $response = $this->deleteJson("/api/backups/kept/{$kept->id}");

        $response->assertStatus(202);
        $response->assertJsonPath('data.async_status.delete', 'pending');
        $task = Task::query()->find($response->json('task_id'));
        $this->assertNotNull($task);
        $this->assertNull($task->username, 'the new project of that name does not get the task');
        $this->assertSame(['backup_id' => $kept->id, 'action' => 'delete', 'project_username' => 'shop'], $task->details);
        Queue::assertPushed(DeleteBackup::class, fn (DeleteBackup $job): bool => $job->backupId === $kept->id);
    }

    /** Five deletes of one kept backup sent together queued five DeleteBackup jobs. */
    public function test_a_kept_backup_already_being_deleted_is_not_deleted_again(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');

        $this->deleteJson("/api/backups/kept/{$kept->id}")->assertStatus(202);
        foreach (range(1, 4) as $_) {
            $again = $this->deleteJson("/api/backups/kept/{$kept->id}");
            $this->assertSame(409, $again->getStatusCode(), (string) $again->getContent());
            $again->assertJsonPath('code', 'backup_deleting');
        }

        Queue::assertPushed(DeleteBackup::class, 1);
        $this->assertSame(1, Task::query()->where('job_type', DeleteBackup::class)->count());
    }

    /** A delete sent beside a restore-into won, and the new project came up with no files. */
    public function test_a_kept_backup_is_not_deleted_while_it_is_restored_into_a_new_project(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');
        $restoreInto = Task::start(
            jobType: RestoreBackupInto::class,
            queue: 'default',
            username: 'copyproj',
            details: ['source' => 'shop', 'target' => 'copyproj', 'backup_id' => $kept->id, 'action' => 'restore_into'],
        );

        $refused = $this->deleteJson("/api/backups/kept/{$kept->id}");

        $this->assertSame(409, $refused->getStatusCode(), (string) $refused->getContent());
        $refused->assertJsonPath('code', 'backup_restoring');
        Queue::assertNotPushed(DeleteBackup::class);
        $this->assertNull($kept->refresh()->deleteStatus());

        $restoreInto->markFailed('done');
        $this->deleteJson("/api/backups/kept/{$kept->id}")->assertStatus(202);
    }

    public function test_a_delete_of_a_live_projects_backup_here_is_not_found(): void
    {
        $attached = $this->attached($this->makeUser('live'));

        $this->deleteJson("/api/backups/kept/{$attached->id}")->assertNotFound();

        Queue::assertNothingPushed();
        $this->assertNull(BackupRecord::query()->find($attached->id)?->deleteStatus());
    }

    public function test_a_project_created_again_under_the_name_sees_none_of_them(): void
    {
        $kept = $this->kept('shop', '2026-11-20 10:00:00');
        $again = $this->makeUser('shop');
        $own = $this->attached($again);

        $this->assertSame([$own->id], array_column($this->getJson('/api/projects/shop/backups')->json('data'), 'id'));
        $this->getJson("/api/projects/shop/backups/{$kept->id}")->assertNotFound();
        $this->deleteJson("/api/projects/shop/backups/{$kept->id}")->assertNotFound();
        $this->assertSame([$kept->id], array_column($this->getJson('/api/backups/kept?project_username=shop')->json('data'), 'id'));
    }

    public function test_keep_backups_reaches_the_delete_and_the_answer_lists_the_kept_ids(): void
    {
        $this->makeUser('shop');
        $asked = $this->deleterKeeping([41, 42]);

        $response = $this->deleteJson('/api/projects/shop?keep_backups=true');

        $response->assertOk();
        $response->assertJsonPath('data.username', 'shop');
        $response->assertJsonPath('kept_backup_ids', [41, 42]);
        $this->assertSame([true], $asked->getArrayCopy());
    }

    public function test_keep_backups_is_read_from_a_json_body_too_and_defaults_to_false(): void
    {
        $this->makeUser('shop');
        $this->makeUser('blog');
        $asked = $this->deleterKeeping([]);

        $this->deleteJson('/api/projects/shop', ['keep_backups' => true])->assertOk();
        $this->deleteJson('/api/projects/blog')->assertOk()->assertJsonPath('kept_backup_ids', []);

        $this->assertSame([true, false], $asked->getArrayCopy());
    }

    public function test_a_keep_backups_that_is_not_a_boolean_is_refused_before_anything_is_deleted(): void
    {
        $this->makeUser('shop');
        $asked = $this->deleterKeeping([]);

        $response = $this->deleteJson('/api/projects/shop?keep_backups=maybe');

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'keep_backups');
        $this->assertSame([], $asked->getArrayCopy());
        $this->assertNotNull(User::findByUsername('shop'));
    }

    public function test_system_info_advertises_the_feature(): void
    {
        $this->assertContains('backup_keep_on_delete', ApiFeatures::ALL);
    }

    /**
     * @param  list<int>  $kept
     * @return \ArrayObject<int, bool> the keep_backups each delete was given
     */
    private function deleterKeeping(array $kept): \ArrayObject
    {
        $asked = new \ArrayObject;
        $this->app->instance(UserController::class, new class($kept, $asked) extends UserController
        {
            /** @param list<int> $kept */
            public function __construct(private readonly array $kept, private readonly \ArrayObject $asked) {}

            protected function projectDeleter(): ProjectDeleter
            {
                return new class($this->kept, $this->asked) extends ProjectDeleter
                {
                    /** @param list<int> $kept */
                    public function __construct(private readonly array $kept, private readonly \ArrayObject $asked) {}

                    public function delete(User $user, bool $keepBackups = false): array
                    {
                        $this->asked[] = $keepBackups;
                        $user->delete();

                        return $this->kept;
                    }
                };
            }
        });

        return $asked;
    }

    private function kept(string $username, string $deletedAt): BackupRecord
    {
        $backup = $this->backupRow(null, $username);
        $backup->forceFill([
            'project_deleted_at' => Carbon::parse($deletedAt, 'UTC'),
            'project_kind' => 'container',
            'mysql_prefix' => $username.'_',
            'deleted_project' => ['version' => 1],
        ])->save();

        return $backup;
    }

    private function attached(User $user): BackupRecord
    {
        return $this->backupRow($user->id, $user->username);
    }

    private function backupRow(?int $userId, string $username): BackupRecord
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => '/opt/panelalpha/backups/disk', 'credentials' => null],
        );
        $backup = BackupRecord::query()->forceCreate([
            'user_id' => $userId,
            'username' => $username,
            'container_id' => $container->id,
            'async_status' => ['backup' => 'completed'],
        ]);
        BackupItem::query()->create([
            'backup_id' => $backup->id,
            'remote_path' => "{$username}/{$backup->id}/home.tar.gz",
            'size_bytes' => 7,
            'details' => ['type' => 'files', 'sha256' => str_repeat('a', 64)],
        ]);

        return $backup;
    }
}
