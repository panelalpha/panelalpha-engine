<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\KeptBackups;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\Exceptions\MysqlUserRefusedException;
use App\System;
use App\System\Project;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\SignInRecordingMysql;
use Tests\TestCase;

/**
 * Which backups a delete with `keep_backups` keeps, what it writes down about the project, and that the detach and
 * the row's delete stand or fall together.
 */
class KeptBackupsTest extends TestCase
{
    use InMemoryDatabase;

    private const SEALED = 'laravel-encrypted:v1:';

    private const APP_HASH = '*6C8989366EAF75BB670AD8EA7A7FC1176A95CEF4';

    private const EXTRA_HASH = '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19';

    private SignInRecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->mysql = new SignInRecordingMysql;
        $this->mysql->logins = [
            'shop_app' => ['plugin' => 'mysql_native_password', 'hash' => self::APP_HASH],
            'shop_extra' => ['plugin' => 'mysql_native_password', 'hash' => self::EXTRA_HASH],
            'shop_socket' => ['plugin' => 'unix_socket', 'hash' => null],
        ];
        $this->mysql->grants = [
            'shop_app' => ['shop_app' => 'ALL PRIVILEGES'],
            'shop_extra' => ['shop_extra' => 'SELECT, INSERT, UPDATE, DELETE', 'shop_app' => 'SELECT'],
            'shop_socket' => ['shop_extra' => 'SELECT'],
        ];
    }

    protected function tearDown(): void
    {
        User::flushEventListeners();
        parent::tearDown();
    }

    public function test_only_the_completed_backups_that_stored_something_are_kept(): void
    {
        $user = $this->shop();
        $completed = $this->backup($user, 'completed', items: 2);
        $empty = $this->backup($user, 'completed', items: 0);
        $failed = $this->backup($user, 'failed', items: 1);
        $pending = $this->backup($user, 'pending', items: 0);

        $kept = KeptBackups::of($this->project($user));

        $this->assertSame([$completed->id], $kept->ids());
        $this->assertTrue($kept->holds($completed->id));
        foreach ([$empty, $failed, $pending] as $other) {
            $this->assertFalse($kept->holds($other->id));
        }
    }

    public function test_the_kept_backups_carry_what_the_project_was_and_lose_it(): void
    {
        $user = $this->shop();
        $completed = $this->backup($user, 'completed', items: 1);
        $kept = KeptBackups::of($this->project($user));

        $kept->recordProject();
        $kept->detachDeleting($user);

        $this->assertNull(User::find($user->id));
        $row = BackupRecord::query()->kept()->find($completed->id);
        $this->assertNotNull($row, 'the backup is kept, without a project');
        $this->assertNull($row->user_id);
        $this->assertSame('shop', $row->username);
        $this->assertNotNull($row->project_deleted_at);
        $this->assertSame('container', $row->project_kind);
        $this->assertSame('shop_', $row->mysql_prefix);

        $snapshot = $row->deleted_project;
        $this->assertSame(1, $snapshot['version']);
        $this->assertSame('container', $snapshot['project_kind']);
        $this->assertSame('dind', $snapshot['runtime']);
        $this->assertSame('/home/shop', $snapshot['home_dir']);
        $this->assertSame([1201, 1202], [$snapshot['uid'], $snapshot['gid']]);
        $this->assertSame('shop_', $snapshot['mysql_prefix']);
        $this->assertSame('shop_app', $snapshot['app_database']);
        $this->assertSame('https://shop.example.test', $snapshot['public_url']);
        $this->assertSame('shop', $snapshot['project']['username']);
        $this->assertSame($user->id, $snapshot['project']['id']);
        $this->assertArrayNotHasKey('password', $snapshot['project']);
        $this->assertArrayNotHasKey('remember_token', $snapshot['project']);
        $this->assertSame(['main'], array_column($snapshot['domains'], 'type'));
        $this->assertSame('shop.example.test', $snapshot['domains'][0]['domain']);
        $this->assertSame(['shop_app', 'shop_extra'], array_column($snapshot['mysql_databases'], 'database'));
        $this->assertSame(['shop_app', 'shop_extra', 'shop_socket', 'shop_gone'], array_column($snapshot['mysql_users'], 'user'));

        $details = $snapshot['project']['details'];
        $this->assertSame('shop_', $details['mysql_prefix']);
        $this->assertSame('node', $details['deploy_strategy'], 'the deploy snapshot a restore starts from');
        $this->assertStringStartsWith(self::SEALED, $details[AppDatabase::PASSWORD_DETAIL], 'secrets stay sealed with the APP_KEY');
        $this->assertStringStartsWith(self::SEALED, $details['env_vars']);
        $this->assertStringNotContainsString('s3cret-db', (string) json_encode($snapshot));
        $this->assertStringNotContainsString('hunter2', (string) json_encode($snapshot));

        $restored = (new User)->setRawAttributes([...$snapshot['project'], 'details' => json_encode($details)], true);
        $this->assertSame('s3cret-db', $restored->getDetails()[AppDatabase::PASSWORD_DETAIL], 'the APP_KEY that sealed them opens them');
        $this->assertSame(['API_KEY' => 'hunter2'], $restored->getDetails()['env_vars']);
    }

    public function test_each_mysql_user_keeps_how_it_signs_in_and_what_it_is_granted_with_its_hash_encrypted(): void
    {
        $user = $this->shop();
        $completed = $this->backup($user, 'completed', items: 1);
        $kept = KeptBackups::of($this->project($user));

        $kept->recordProject();
        $kept->detachDeleting($user);

        $row = BackupRecord::query()->kept()->findOrFail($completed->id);
        $users = array_column($row->deleted_project['mysql_users'] ?? [], null, 'user');
        $this->assertSame('mysql_native_password', $users['shop_extra']['plugin']);
        $this->assertSame(['shop_extra' => 'SELECT, INSERT, UPDATE, DELETE', 'shop_app' => 'SELECT'], $users['shop_extra']['grants']);
        $this->assertSame(['shop_app' => 'ALL PRIVILEGES'], $users['shop_app']['grants']);
        $this->assertSame('unix_socket', $users['shop_socket']['plugin'], 'a login without a hash keeps its plugin');
        $this->assertSame(['shop_extra' => 'SELECT'], $users['shop_socket']['grants']);
        $this->assertNull($users['shop_gone']['plugin'], 'a user the server no longer has');
        $this->assertSame([], $users['shop_gone']['grants']);
        $this->assertSame(['note' => 'reporting'], $users['shop_extra']['details']);

        $this->assertSame(['shop_app' => self::APP_HASH, 'shop_extra' => self::EXTRA_HASH], $row->mysql_password_hashes);
        $stored = (string) DB::table('backups')->where('id', $completed->id)->value('mysql_password_hashes');
        $this->assertStringNotContainsString(self::EXTRA_HASH, $stored, 'the hashes are encrypted at rest');
        $this->assertStringNotContainsString(self::APP_HASH, (string) DB::table('backups')->where('id', $completed->id)->value('deleted_project'));
        $this->assertArrayNotHasKey('mysql_password_hashes', $row->toArray());
    }

    public function test_a_mysql_server_that_cannot_answer_stops_the_delete_before_anything_is_written(): void
    {
        $user = $this->shop();
        $completed = $this->backup($user, 'completed', items: 1);
        $this->mysql->refusal = new MysqlUserRefusedException("Reading how MySQL user 'shop_app' signs in failed: Lost connection");

        try {
            KeptBackups::of($this->project($user));
            $this->fail('The project was written down without its MySQL users.');
        } catch (MysqlUserRefusedException $e) {
            $this->assertStringContainsString('Lost connection', $e->getMessage());
        }

        $this->assertNull(BackupRecord::query()->find($completed->id)?->deleted_project);
    }

    public function test_nothing_is_asked_of_the_mysql_server_when_nothing_is_kept_or_it_is_written_down_already(): void
    {
        $user = $this->shop();
        $this->backup($user, 'failed', items: 1);
        $this->mysql->refusal = new MysqlUserRefusedException('not to be asked');

        $this->assertSame([], KeptBackups::of($this->project($user))->ids());

        $completed = $this->backup($user, 'completed', items: 1);
        $completed->forceFill(['deleted_project' => ['version' => 1]])->save();

        $this->assertSame([$completed->id], KeptBackups::of($this->project($user))->ids());
        $this->assertSame([], $this->mysql->asked->getArrayCopy());
    }

    public function test_a_failed_row_delete_leaves_the_backups_with_the_project_and_a_retry_works(): void
    {
        $user = $this->shop();
        $completed = $this->backup($user, 'completed', items: 1);
        $kept = KeptBackups::of($this->project($user));
        $kept->recordProject();
        User::deleting(static function (): void {
            throw new RuntimeException('database is locked');
        });

        try {
            $kept->detachDeleting($user);
            $this->fail('The row delete was expected to fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is locked', $e->getMessage());
        }

        $this->assertNotNull(User::find($user->id));
        $this->assertSame($user->id, BackupRecord::query()->find($completed->id)?->user_id, 'the backup is still the project\'s');
        $this->assertSame(0, BackupRecord::query()->kept()->count());

        User::flushEventListeners();
        $user->domains()->delete();
        $retry = KeptBackups::of($this->project($user->fresh()));
        $retry->recordProject();
        $retry->detachDeleting($user->fresh());

        $row = BackupRecord::query()->kept()->find($completed->id);
        $this->assertNotNull($row);
        $this->assertSame(
            'shop.example.test',
            $row->deleted_project['domains'][0]['domain'] ?? null,
            'the project as it was before the first teardown, not what that teardown left',
        );
    }

    public function test_a_project_created_again_under_the_name_owns_none_of_them(): void
    {
        $user = $this->shop();
        $completed = $this->backup($user, 'completed', items: 1);
        $kept = KeptBackups::of($this->project($user));
        $kept->recordProject();
        $kept->detachDeleting($user);

        $again = $this->makeUser('shop');

        $this->assertSame(0, $again->backups()->count());
        $this->assertSame([$completed->id], BackupRecord::query()->kept()->where('username', 'shop')->pluck('id')->all());
    }

    private function shop(): User
    {
        $user = $this->makeUser('shop', [
            'template' => 'dind',
            'mysql_prefix' => 'shop_',
            'UID' => 1201,
            'GID' => 1202,
            'deploy_strategy' => 'node',
            'env_vars' => ['API_KEY' => 'hunter2'],
            AppDatabase::PASSWORD_DETAIL => 's3cret-db',
        ], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_app']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_extra']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_app']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_extra', 'details' => ['note' => 'reporting']]);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_socket']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_gone']);

        return $user;
    }

    private function backup(User $user, string $status, int $items): BackupRecord
    {
        $container = BackupContainer::query()->firstOrCreate(
            ['name' => 'disk'],
            ['driver' => 'local', 'location' => '/opt/panelalpha/backups/disk', 'credentials' => null],
        );
        $backup = BackupRecord::query()->create([
            'user_id' => $user->id,
            'username' => $user->username,
            'container_id' => $container->id,
            'async_status' => ['backup' => $status],
        ]);
        for ($i = 0; $i < $items; $i++) {
            BackupItem::query()->create([
                'backup_id' => $backup->id,
                'remote_path' => "{$user->username}/{$backup->id}/item-{$i}.tar.gz",
                'size_bytes' => 10,
                'details' => ['type' => 'files', 'sha256' => str_repeat('a', 64)],
            ]);
        }

        return $backup;
    }

    /** The MySQL server is the one the test set up: how each user signs in, and what it is granted. */
    private function project(User $user): Project
    {
        return new Project(new class($this->mysql) extends System
        {
            public function __construct(private readonly Mysql $fake) {}

            public function mysql(): Mysql
            {
                return $this->fake;
            }
        }, $user);
    }
}
