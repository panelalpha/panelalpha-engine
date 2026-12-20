<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackupInto;
use App\Lib\Host\ApiFeatures;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\MysqlUser;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingMysql;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BackupRestoreIntoHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    /** @var list<string> created here when the environment has no engine templates installed; removed again */
    private array $createdTemplateDirs = [];

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageRoot = sys_get_temp_dir().'/pa-backup-into-http-'.bin2hex(random_bytes(4));
        $this->bootInMemoryDatabase();
        $this->provideTemplate('dind');
        $this->provideTemplate('default');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->bindMysql();
        mkdir($this->storageRoot, 0777, true);
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        exec('rm -rf '.escapeshellarg($this->storageRoot));
        foreach ($this->createdTemplateDirs as $dir) {
            @rmdir($dir);
            @rmdir(dirname($dir));
            @rmdir(dirname($dir, 2));
        }
        parent::tearDown();
    }

    /**
     * A create refuses a template that is not installed, and the create path
     * reads the engine's own template directory rather than a bound one.
     */
    private function provideTemplate(string $template): void
    {
        $dir = (new System)->projectFilesTemplateDirPath($template);
        if (is_dir($dir)) {
            return;
        }

        if (! @mkdir($dir, 0777, true)) {
            $this->markTestSkipped("The {$template} project template is not installed in this environment.");
        }

        $this->createdTemplateDirs[] = $dir;
    }

    /** The names a restore would create are looked up on sites-db, which answers from what a test set. */
    private function bindMysql(): void
    {
        $this->mysql = new RecordingMysql();
        $this->app->instance(System::class, new class($this->mysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        });
    }

    public function test_a_container_backup_restores_into_a_new_pending_project(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), [
            'new_username' => 'copyproj',
            'domain' => 'copyproj.test',
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.username', 'copyproj');
        $response->assertJsonPath('data.domain', 'copyproj.test');
        $response->assertJsonPath('data.status', 'pending');
        $this->assertIsInt($response->json('task_id'));

        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('pending', $target->asyncStatus()['restore']);
        $this->assertSame('dind', $target->getDetails()['template']);
        $this->assertSame($source->getDeployStrategy(), $target->getDeployStrategy());

        Queue::assertPushed(RestoreBackupInto::class, static fn (RestoreBackupInto $job): bool => $job->backupId === $backup->id
            && $job->targetUsername === 'copyproj');

        $backup->refresh();
        $this->assertNull($backup->restore_details);
        $this->assertSame('completed', $backup->backupStatus());
    }

    public function test_the_backup_is_recorded_on_the_new_projects_task(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $task = Task::query()->findOrFail((int) $response->json('task_id'));
        $this->assertSame('copyproj', $task->username);
        $this->assertSame('restore_into', $task->details['action']);
        $this->assertSame($backup->id, $task->details['backup_id']);
        $this->assertSame($source->username, $task->details['source']);
    }

    public function test_a_php_hosting_backup_restores_into_a_new_php_hosting_project(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.status', 'pending');
        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('default', $target->getTemplate());
        $this->assertSame('pending', $target->asyncStatus()['restore']);
        $this->assertSame([], $this->mysql->recorded(), 'the databases are made by the task, not the call');
        Queue::assertPushed(RestoreBackupInto::class, static fn (RestoreBackupInto $job): bool => $job->targetUsername === 'copyproj');
    }

    /**
     * The new project would record the database as its own and drop it when deleted. The refusal says the name comes
     * from the project name, and to choose another one, so it does not read as a fault of the backup.
     */
    public function test_a_database_name_the_server_already_has_is_a_409(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');
        $this->mysql->existingDatabases = ['copyproj_wp'];

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'database_exists');
        $response->assertJsonPath('problems.0.field', 'new_username');
        $response->assertJsonPath(
            'problems.0.message',
            "The new project's database would be named 'copyproj_wp', which already exists. Every database and database "
            ."user restored from the backup is renamed to start with the new project's prefix 'copyproj_', which comes from "
            .'the project name, so use a project name for which none of these names is taken yet.',
        );
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    /** Restoring under a name a project already has is refused naming that project, not one of its databases. */
    public function test_a_project_name_already_taken_is_refused_by_name_before_its_databases(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');
        $this->makeUser('copyproj', ['template' => 'default', 'mysql_prefix' => 'copyproj_']);
        $this->mysql->existingDatabases = ['copyproj_wp'];

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj2.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'name_taken');
        $response->assertJsonPath('problems.0.field', 'new_username');
        $response->assertJsonPath('problems.0.message', "A project named 'copyproj' already exists. Choose another name.");
        Queue::assertNothingPushed();
    }

    public function test_a_database_user_name_another_project_holds_is_a_409(): void
    {
        $source = $this->classicUser();
        MysqlUser::create(['user_id' => $source->id, 'user' => $source->getMysqlPrefix().'wpuser']);
        $other = $this->classicUser();
        MysqlUser::create(['user_id' => $other->id, 'user' => 'copyproj_wpuser']);
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'database_exists');
        $this->assertStringContainsString("database user would be named 'copyproj_wpuser'", (string) $response->json('problems.0.message'));
        Queue::assertNothingPushed();
    }

    /** The login keeps its password under the new prefix, so the restored files need only the names changed. */
    public function test_a_container_backup_holding_another_database_is_restored(): void
    {
        $source = $this->dindUser();
        $shop = $source->getMysqlPrefix().'shop';
        MysqlUser::create(['user_id' => $source->id, 'user' => $shop]);
        $this->mysql->grants = [$shop => [$shop => 'ALL PRIVILEGES']];
        $this->mysql->nativeHashes = [$shop => '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'];
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, AppDatabase::nameFor($source));
        $this->addDatabaseItem($backup, $shop);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('dind', User::findByUsername('copyproj')?->getTemplate());
        Queue::assertPushed(RestoreBackupInto::class);
    }

    /** A login whose password travels as no mysql_native_password hash cannot be carried, and the database it uses is named. */
    public function test_a_database_whose_login_signs_in_another_way_is_refused_by_name(): void
    {
        $source = $this->dindUser();
        $shop = $source->getMysqlPrefix().'shop';
        MysqlUser::create(['user_id' => $source->id, 'user' => $shop.'user']);
        $this->mysql->grants = [$shop.'user' => [$shop => 'SELECT, INSERT']];
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, AppDatabase::nameFor($source));
        $this->addDatabaseItem($backup, $shop);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'restore_into_database_unsupported');
        $this->assertStringContainsString("Database '{$shop}'", (string) $response->json('problems.0.message'));
        $this->assertStringContainsString("'{$shop}user'", (string) $response->json('problems.0.message'));
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    /** @return iterable<string, array{bool}> */
    public static function runtimes(): iterable
    {
        yield 'container' => [true];
        yield 'php hosting' => [false];
    }

    /** A new project could not be given the PostgreSQL users that sign in to the backup's databases. */
    #[DataProvider('runtimes')]
    public function test_a_backup_holding_a_postgresql_database_is_refused_before_anything_is_created(bool $container): void
    {
        $source = $container ? $this->dindUser() : $this->classicUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'app', 'pgsql_database');

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'backup');
        $response->assertJsonPath('problems.0.code', 'restore_into_pgsql_unsupported');
        $this->assertStringContainsString($source->getMysqlPrefix().'app', (string) $response->json('problems.0.message'));
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_system_info_lists_the_feature(): void
    {
        $this->assertContains('backup_restore_into_classic', ApiFeatures::ALL);
    }

    public function test_a_backup_holding_only_the_application_database_is_restored(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->addDatabaseItem($backup, AppDatabase::nameFor($source));

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RestoreBackupInto::class);
    }

    public function test_an_incomplete_backup_is_a_409(): void
    {
        $source = $this->dindUser();
        $container = $this->localContainer();
        $backup = new BackupRecord();
        $backup->user_id = $source->id;
        $backup->username = $source->username;
        $backup->container_id = $container->id;
        $backup->async_status = ['backup' => 'pending'];
        $backup->save();

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', 'backup_not_completed');
        Queue::assertNothingPushed();
    }

    public function test_another_projects_backup_is_a_404(): void
    {
        $owner = $this->dindUser();
        $other = $this->dindUser();
        $backup = $this->completedBackup($owner, $this->localContainer());

        $response = $this->postJson($this->uri($other, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test']);

        $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertNothingPushed();
    }

    public function test_the_new_project_needs_a_name(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), ['domain' => 'copyproj.test']);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonValidationErrors('new_username');
        Queue::assertNothingPushed();
    }

    public function test_a_taken_name_is_refused(): void
    {
        $source = $this->dindUser();
        $taken = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), [
            'new_username' => $taken->username,
            'domain' => 'copyproj.test',
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'name_taken');
        Queue::assertNothingPushed();
    }

    public function test_the_new_project_is_created_with_the_limits_and_settings_asked_for(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), [
            'new_username' => 'copyproj',
            'domain' => 'copyproj.test',
            'limits' => ['disk' => 2048, 'memory' => 512, 'cpu' => 1, 'inodes' => 100000, 'subdomains' => 3],
            'settings' => ['php_fpm_pool_settings' => 'pm.max_children = 4'],
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $details = User::findByUsername('copyproj')?->getDetails() ?? [];
        $this->assertSame(2048, $details['disk_space_limit']);
        $this->assertSame(512, $details['memory_limit']);
        $this->assertEquals(1.0, $details['cpu_limit']);
        $this->assertSame(100000, $details['inodes_limit']);
        $this->assertSame(3, $details['subdomains_limit']);
        $this->assertSame('pm.max_children = 4', $details['php_fpm_pool_settings']);
        Queue::assertPushed(RestoreBackupInto::class);
    }

    public function test_the_flat_spelling_sets_the_same_limits(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), [
            'new_username' => 'copyproj',
            'domain' => 'copyproj.test',
            'disk_space_limit' => 2048,
            'memory_limit' => 512,
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $details = User::findByUsername('copyproj')?->getDetails() ?? [];
        $this->assertSame(2048, $details['disk_space_limit']);
        $this->assertSame(512, $details['memory_limit']);
    }

    public function test_a_backup_larger_than_the_disk_limit_is_refused_before_anything_is_created(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->setFilesSize($backup, 3 * 1024 * 1024);

        $typed = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['disk' => 2]]);
        $flat = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'disk_space_limit' => 2]);

        $this->assertSame(422, $typed->getStatusCode(), (string) $typed->getContent());
        $typed->assertJsonPath('problems.0.field', 'limits.disk');
        $typed->assertJsonPath('problems.0.code', 'backup_exceeds_disk_limit');
        $typed->assertJsonPath('problems.0.size_bytes', 3 * 1024 * 1024);
        $typed->assertJsonPath('problems.0.limit_bytes', 2 * 1024 * 1024);
        $this->assertSame(422, $flat->getStatusCode(), (string) $flat->getContent());
        $flat->assertJsonPath('problems.0.field', 'disk_space_limit');
        $flat->assertJsonPath('problems.0.code', 'backup_exceeds_disk_limit');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    /** 0 is no limit a project can be made under (-1 is "no limit"): refused before anything is created. */
    public function test_a_disk_limit_of_zero_refuses_any_backup_before_anything_is_created(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->setFilesSize($backup, 1024);

        $typed = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['disk' => 0]]);
        $flat = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'disk_space_limit' => 0]);

        $this->assertSame(422, $typed->getStatusCode(), (string) $typed->getContent());
        $typed->assertJsonPath('problems.0.field', 'limits.disk');
        $typed->assertJsonPath('problems.0.code', 'disk_space_limit_min');
        $this->assertSame(422, $flat->getStatusCode(), (string) $flat->getContent());
        $flat->assertJsonPath('problems.0.code', 'disk_space_limit_min');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    public function test_a_backup_within_the_disk_limit_or_with_none_is_restored(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->setFilesSize($backup, 3 * 1024 * 1024);

        $fits = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyone', 'domain' => 'copyone.test', 'limits' => ['disk' => 3]]);
        $unlimited = $this->postJson($this->uri($source, $backup), ['new_username' => 'copytwo', 'domain' => 'copytwo.test', 'limits' => ['disk' => -1]]);

        $this->assertSame(202, $fits->getStatusCode(), (string) $fits->getContent());
        $this->assertSame(202, $unlimited->getStatusCode(), (string) $unlimited->getContent());
    }

    public function test_an_invalid_limit_creates_nothing(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source, $this->localContainer());

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['cpu' => -3]]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'limits.cpu');
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNothingPushed();
    }

    /** A PHP hosting project runs no Docker daemon of its own, so it may have less memory than a container project. */
    public function test_a_php_hosting_project_gets_the_limits_and_settings_its_kind_takes(): void
    {
        $classic = $this->classicUser();
        $container = $this->dindUser();
        $limits = ['disk' => 2048, 'memory' => 128];
        $settings = ['php_fpm_pool_settings' => "pm.max_children = 4\nphp_admin_value[memory_limit] = 96M"];

        $response = $this->postJson($this->uri($classic, $this->completedBackup($classic, $this->localContainer())), [
            'new_username' => 'copyproj',
            'domain' => 'copyproj.test',
            'limits' => $limits,
            'settings' => $settings,
        ]);
        $refused = $this->postJson($this->uri($container, $this->completedBackup($container, $this->localContainer())), [
            'new_username' => 'copytwo',
            'domain' => 'copytwo.test',
            'limits' => $limits,
        ]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $target = User::findByUsername('copyproj');
        $this->assertNotNull($target);
        $this->assertSame('default', $target->getTemplate());
        $this->assertSame(2048, $target->getDetails()['disk_space_limit']);
        $this->assertSame(128, $target->getDetails()['memory_limit']);
        $this->assertSame('4', $target->getPhpFpmPoolSettings()['pm.max_children']);
        $this->assertSame('96M', $target->getPhpFpmPoolSettings()['php_admin_value[memory_limit]']);
        $this->assertSame(422, $refused->getStatusCode(), (string) $refused->getContent());
        $refused->assertJsonPath('problems.0.field', 'limits.memory');
        $this->assertNull(User::findByUsername('copytwo'));
    }

    public function test_a_php_hosting_backup_larger_than_the_disk_limit_is_refused_before_anything_is_created(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source, $this->localContainer());
        $this->setFilesSize($backup, 3 * 1024 * 1024);
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['disk' => 3]]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'limits.disk');
        $response->assertJsonPath('problems.0.code', 'backup_exceeds_disk_limit');
        $response->assertJsonPath('problems.0.size_bytes', 3 * 1024 * 1024 + 1);
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertSame([], $this->mysql->recorded());
        Queue::assertNothingPushed();
    }

    public function test_the_engine_says_its_restore_into_takes_limits(): void
    {
        $this->assertContains('backup_restore_into', ApiFeatures::ALL);
    }

    private function setFilesSize(BackupRecord $backup, int $bytes): void
    {
        $backup->items()->update(['size_bytes' => $bytes]);
        $backup->unsetRelation('items');
    }

    private function uri(User $source, BackupRecord $backup): string
    {
        return "/api/projects/{$source->username}/backups/{$backup->id}/restore-into";
    }

    private function dindUser(): User
    {
        return $this->makeUser('d'.bin2hex(random_bytes(4)), [
            'template' => 'dind',
            'deploy_strategy' => 'compose',
            'deploy_label' => 'Compose',
            'mysql_prefix' => 'd',
        ]);
    }

    private function classicUser(): User
    {
        return $this->makeUser('c'.bin2hex(random_bytes(4)), ['template' => 'default', 'mysql_prefix' => 'c']);
    }

    private function localContainer(): BackupContainer
    {
        $container = new BackupContainer();
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = $this->storageRoot;
        $container->credentials = null;
        $container->save();

        return $container;
    }

    private function completedBackup(User $user, BackupContainer $container): BackupRecord
    {
        $backup = BackupRecord::prepare($user, $container, 'api');
        $backup->setBackupStatus('completed');
        $backup->save();

        $key = $user->username.'/'.$backup->id.'/files.tar.gz';
        $path = $this->storageRoot.'/'.$key;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'stub-files');

        $item = new BackupItem();
        $item->backup_id = $backup->id;
        $item->remote_path = $key;
        $item->size_bytes = strlen('stub-files');
        $item->details = ['type' => 'files', 'name' => 'files', 'sha256' => hash('sha256', 'stub-files')];
        $item->save();

        return $backup->fresh(['container', 'items']);
    }

    private function addDatabaseItem(BackupRecord $backup, string $name, string $type = 'database'): void
    {
        $item = new BackupItem();
        $item->backup_id = $backup->id;
        $item->remote_path = $backup->username.'/'.$backup->id.'/'.$name.'.sql.gz';
        $item->size_bytes = 1;
        $item->details = ['type' => $type, 'name' => $name, 'sha256' => hash('sha256', $name)];
        $item->save();
        $backup->unsetRelation('items');
    }
}
