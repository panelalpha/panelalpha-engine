<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackupInto;
use App\Lib\Host\ApiFeatures;
use App\Lib\Project\ProvisionEnvironment;
use App\Lib\Project\SystemProvisionEnvironment;
use App\Models\Backup as BackupRecord;
use App\Models\BackupItem;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\KeptBackupFixture;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingMysql;
use Tests\Support\SignInRecordingMysql;
use Tests\TestCase;

/** POST /backups/kept/{id}/restore-into: the body, checks and answer of a restore-into of a live project's backup. */
class KeptBackupRestoreIntoHttpTest extends TestCase
{
    use InMemoryDatabase;
    use KeptBackupFixture;

    private const EXTRA_HASH = '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19';

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->app->instance(ProvisionEnvironment::class, $this->withTemplates(new SystemProvisionEnvironment));
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->mysql = new RecordingMysql;
        $this->app->instance(System::class, new class($this->mysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        });
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_kept_container_backup_restores_into_a_new_pending_project(): void
    {
        $backup = $this->keptShop();

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.username', 'copyproj');
        $response->assertJsonPath('data.domain', 'copyproj.test');
        $response->assertJsonPath('data.status', 'pending');
        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('pending', $target->asyncStatus()['restore']);
        $this->assertSame('dind', $target->getTemplate());
        $this->assertSame('node', $target->getDeployStrategy(), 'the deploy snapshot the deleted project had');
        $this->assertSame([], $this->mysql->recorded(), 'the databases are made by the task, not the call');

        $task = Task::query()->findOrFail((int) $response->json('task_id'));
        $this->assertSame('copyproj', $task->username);
        $this->assertSame('restore_into', $task->details['action']);
        $this->assertSame($backup->id, $task->details['backup_id']);
        $this->assertSame('shop', $task->details['source']);
        Queue::assertPushed(RestoreBackupInto::class, static fn (RestoreBackupInto $job): bool => $job->backupId === $backup->id
            && $job->targetUsername === 'copyproj');
        $this->assertNotNull(BackupRecord::query()->kept()->find($backup->id), 'the kept backup stays');
    }

    /** The other order: a restore-into sent while a delete of the backup is queued found no backup. */
    public function test_a_backup_being_deleted_is_not_restored_and_no_project_is_created(): void
    {
        $backup = $this->keptShop();
        $this->deleteJson("/api/backups/kept/{$backup->id}")->assertStatus(202);

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_deleting');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNotPushed(RestoreBackupInto::class);
    }

    /** A restore-into being started holds the backup: a delete is refused until its task is queued and has finished. */
    public function test_a_delete_is_refused_once_a_restore_into_was_queued(): void
    {
        $backup = $this->keptShop();
        $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test'])->assertStatus(202);

        $this->deleteJson("/api/backups/kept/{$backup->id}")->assertStatus(409)->assertJsonPath('code', 'backup_restoring');
    }

    public function test_a_kept_php_hosting_backup_restores_into_a_php_hosting_project_with_the_limits_its_kind_takes(): void
    {
        $backup = $this->keptBlog();

        $response = $this->postJson($this->uri($backup), [
            'new_username' => 'copyproj',
            'domain' => 'copyproj.test',
            'limits' => ['disk' => 2048, 'memory' => 128],
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('default', $target->getTemplate());
        $this->assertSame(128, $target->getDetails()['memory_limit']);
    }

    public function test_a_container_project_is_held_to_the_memory_floor_of_its_kind(): void
    {
        $response = $this->postJson($this->uri($this->keptShop()), [
            'new_username' => 'copyproj',
            'domain' => 'copyproj.test',
            'limits' => ['memory' => 128],
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'limits.memory');
        $this->assertNull(User::findByUsername('copyproj'));
    }

    public function test_a_database_name_the_server_already_has_is_a_409(): void
    {
        $backup = $this->keptShop();
        $this->mysql->existingDatabases = ['copyproj_extra'];

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'database_exists');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_database_whose_login_signed_in_another_way_is_refused_by_name(): void
    {
        $response = $this->postJson($this->uri($this->keptShop(socketLogin: true)), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'restore_into_database_unsupported');
        $this->assertStringContainsString("'shop_socket'", (string) $response->json('problems.0.message'));
        $this->assertNull(User::findByUsername('copyproj'));
    }

    /** The project's PostgreSQL databases and users went with it; the kept backup stays, holding the dump. */
    public function test_a_backup_holding_a_postgresql_database_is_kept_and_refused_before_anything_is_created(): void
    {
        $backup = $this->keptBlog();
        BackupItem::query()->create([
            'backup_id' => $backup->id,
            'remote_path' => "blog/{$backup->id}/pgsql-database-blog_app.sql.gz",
            'size_bytes' => 10,
            'details' => ['type' => 'pgsql_database', 'name' => 'blog_app', 'sha256' => hash('sha256', 'blog_app')],
        ]);

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'restore_into_pgsql_unsupported');
        $this->assertStringContainsString('blog_app', (string) $response->json('problems.0.message'));
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertNotNull(BackupRecord::query()->kept()->find($backup->id));
        Queue::assertNothingPushed();
    }

    public function test_a_backup_larger_than_the_disk_limit_is_refused_before_anything_is_created(): void
    {
        $backup = $this->keptShop();
        $backup->items()->update(['size_bytes' => 3 * 1024 * 1024]);

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['disk' => 2]]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'limits.disk');
        $response->assertJsonPath('problems.0.code', 'backup_exceeds_disk_limit');
        $this->assertNull(User::findByUsername('copyproj'));
    }

    public function test_a_backup_that_records_no_project_is_a_409(): void
    {
        $backup = $this->keptShop();
        $backup->forceFill(['deleted_project' => null])->save();

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_without_project_record');
        $this->assertNull(User::findByUsername('copyproj'));
    }

    /** Its ~/.panelalpha went with the deleted project's account, so the call says so before a project is made. */
    public function test_a_container_backup_taken_before_backups_held_the_account_config_is_a_409(): void
    {
        $backup = $this->keptShop();
        $backup->items()->where('details->type', 'manifest')->delete();

        $response = $this->postJson($this->uri($backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_without_account_config');
        $this->assertStringContainsString('~/.panelalpha', (string) $response->json('problems.0.message'));
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_live_projects_backup_and_an_unknown_id_are_not_found(): void
    {
        $live = $this->makeUser('live', ['template' => 'dind', 'mysql_prefix' => 'live_']);
        $attached = $this->completedBackupOf($live);

        $this->postJson("/api/backups/kept/{$attached->id}/restore-into", ['new_username' => 'copyproj'])->assertNotFound();
        $this->postJson('/api/backups/kept/999999/restore-into', ['new_username' => 'copyproj'])->assertNotFound();
        $this->assertNull(User::findByUsername('copyproj'));
    }

    public function test_the_new_project_needs_a_name(): void
    {
        $response = $this->postJson($this->uri($this->keptShop()), ['domain' => 'copyproj.test']);

        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'new_username');
    }

    public function test_system_info_lists_the_feature(): void
    {
        $this->assertContains('backup_kept_restore_into', ApiFeatures::ALL);
    }

    private function uri(BackupRecord $backup): string
    {
        return "/api/backups/kept/{$backup->id}/restore-into";
    }

    private function keptShop(bool $socketLogin = false): BackupRecord
    {
        $user = $this->makeUser('shop', [
            'template' => 'dind',
            'mysql_prefix' => 'shop_',
            'deploy_strategy' => 'node',
            AppDatabase::PASSWORD_DETAIL => 's3cret-db',
        ], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_app']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_extra']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_extra']);
        $mysql = new SignInRecordingMysql;
        $mysql->logins = ['shop_extra' => ['plugin' => 'mysql_native_password', 'hash' => self::EXTRA_HASH]];
        $mysql->grants = ['shop_extra' => ['shop_extra' => 'ALL PRIVILEGES']];
        if ($socketLogin) {
            MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_socket']);
            $mysql->logins['shop_socket'] = ['plugin' => 'unix_socket', 'hash' => null];
            $mysql->grants['shop_socket'] = ['shop_extra' => 'SELECT'];
        }

        return $this->keptBackupOf($user, $mysql, ['shop_app', 'shop_extra']);
    }

    private function keptBlog(): BackupRecord
    {
        $user = $this->makeUser('blog', ['template' => 'default', 'mysql_prefix' => 'blog_'], 'blog.example.test');
        $this->makeMainDomain($user, 'blog.example.test');
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'blog_wp']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'blog_wpuser']);
        $mysql = new SignInRecordingMysql;
        $mysql->logins = ['blog_wpuser' => ['plugin' => 'mysql_native_password', 'hash' => self::EXTRA_HASH]];
        $mysql->grants = ['blog_wpuser' => ['blog_wp' => 'ALL PRIVILEGES']];

        return $this->keptBackupOf($user, $mysql, ['blog_wp']);
    }

    /** The host as it is, holding both templates a restore-into creates from. */
    private function withTemplates(ProvisionEnvironment $host): ProvisionEnvironment
    {
        return new class($host) implements ProvisionEnvironment
        {
            public function __construct(private readonly ProvisionEnvironment $host) {}

            public function usernameRowExists(string $username): bool
            {
                return $this->host->usernameRowExists($username);
            }

            public function usernameAvailableOnHost(string $username): bool
            {
                return $this->host->usernameAvailableOnHost($username);
            }

            public function usernameHolders(string $username): array
            {
                return $this->host->usernameHolders($username);
            }

            public function templates(): array
            {
                return ['default', 'dind'];
            }

            public function domainOrAliasExists(string $domain): bool
            {
                return $this->host->domainOrAliasExists($domain);
            }

            public function freeDedicatedIpExists(int $family): bool
            {
                return $this->host->freeDedicatedIpExists($family);
            }
        };
    }
}
