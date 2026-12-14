<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackupInto;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A backup restored into a new project makes its databases within the MySQL databases limit the new project is given,
 * counted as a database create counts them, and is refused before anything is created when it holds more. A container
 * project's application database is made whatever the limit, as its deploy makes it.
 */
class RestoreIntoDatabaseLimitHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $storageRoot;

    /** @var list<string> */
    private array $createdTemplateDirs = [];

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageRoot = sys_get_temp_dir().'/pa-restore-into-db-limit-'.bin2hex(random_bytes(4));
        $this->bootInMemoryDatabase();
        $this->provideTemplate('dind');
        $this->provideTemplate('default');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->mysql = new RecordingMysql();
        $this->app->instance(System::class, new class($this->mysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        });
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

    public function test_a_php_hosting_backup_with_a_database_is_refused_at_a_limit_of_zero(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source);
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');

        $typed = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['mysql_databases' => 0]]);
        $flat = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'mysql_databases_limit' => 0]);

        $this->assertSame(422, $typed->getStatusCode(), (string) $typed->getContent());
        $typed->assertJsonPath('problems.0.field', 'limits.mysql_databases');
        $typed->assertJsonPath('problems.0.code', 'backup_exceeds_mysql_databases_limit');
        $typed->assertJsonPath('problems.0.databases', 1);
        $typed->assertJsonPath('problems.0.limit', 0);
        $this->assertSame(422, $flat->getStatusCode(), (string) $flat->getContent());
        $flat->assertJsonPath('problems.0.field', 'mysql_databases_limit');
        $flat->assertJsonPath('problems.0.code', 'backup_exceeds_mysql_databases_limit');
        $this->assertNull(User::findByUsername('copyproj'));
        $this->assertSame([], $this->mysql->recorded());
        Queue::assertNotPushed(RestoreBackupInto::class);
    }

    public function test_a_php_hosting_backup_with_more_databases_than_the_limit_is_refused(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source);
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'shop');

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['mysql_databases' => 1]]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_exceeds_mysql_databases_limit');
        $response->assertJsonPath('problems.0.databases', 2);
        $this->assertNull(User::findByUsername('copyproj'));
    }

    public function test_a_container_backup_with_another_database_is_refused_at_a_limit_of_zero(): void
    {
        $source = $this->dindUser();
        $shop = $source->getMysqlPrefix().'shop';
        MysqlUser::create(['user_id' => $source->id, 'user' => $shop]);
        $this->mysql->grants = [$shop => [$shop => 'ALL PRIVILEGES']];
        $this->mysql->nativeHashes = [$shop => '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'];
        $backup = $this->completedBackup($source);
        $this->addDatabaseItem($backup, AppDatabase::nameFor($source));
        $this->addDatabaseItem($backup, $shop);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['mysql_databases' => 0]]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.code', 'backup_exceeds_mysql_databases_limit');
        $response->assertJsonPath('problems.0.databases', 1);
        $this->assertNull(User::findByUsername('copyproj'));
        Queue::assertNotPushed(RestoreBackupInto::class);
    }

    public function test_a_container_backup_holding_only_its_application_database_is_restored_at_a_limit_of_zero(): void
    {
        $source = $this->dindUser();
        $backup = $this->completedBackup($source);
        $this->addDatabaseItem($backup, AppDatabase::nameFor($source));

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['mysql_databases' => 0]]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        Queue::assertPushed(RestoreBackupInto::class);
    }

    public function test_a_backup_within_the_limit_or_with_none_is_restored(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source);
        $this->addDatabaseItem($backup, $source->getMysqlPrefix().'wp');

        $fits = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyone', 'domain' => 'copyone.test', 'limits' => ['mysql_databases' => 1]]);
        $unlimited = $this->postJson($this->uri($source, $backup), ['new_username' => 'copytwo', 'domain' => 'copytwo.test', 'limits' => ['mysql_databases' => -1]]);
        $unset = $this->postJson($this->uri($source, $backup), ['new_username' => 'copythree', 'domain' => 'copythree.test']);

        $this->assertSame(202, $fits->getStatusCode(), (string) $fits->getContent());
        $this->assertSame(202, $unlimited->getStatusCode(), (string) $unlimited->getContent());
        $this->assertSame(202, $unset->getStatusCode(), (string) $unset->getContent());
    }

    public function test_a_backup_without_a_database_is_restored_at_a_limit_of_zero(): void
    {
        $source = $this->classicUser();
        $backup = $this->completedBackup($source);

        $response = $this->postJson($this->uri($source, $backup), ['new_username' => 'copyproj', 'domain' => 'copyproj.test', 'limits' => ['mysql_databases' => 0]]);

        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    }

    private function uri(User $source, BackupRecord $backup): string
    {
        return "/api/projects/{$source->username}/backups/{$backup->id}/restore-into";
    }

    /** A create refuses a template that is not installed. */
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

    private function completedBackup(User $user): BackupRecord
    {
        $container = new BackupContainer();
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = $this->storageRoot;
        $container->credentials = null;
        $container->save();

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

    private function addDatabaseItem(BackupRecord $backup, string $name): void
    {
        $item = new BackupItem();
        $item->backup_id = $backup->id;
        $item->remote_path = $backup->username.'/'.$backup->id.'/'.$name.'.sql.gz';
        $item->size_bytes = 1;
        $item->details = ['type' => 'database', 'name' => $name, 'sha256' => hash('sha256', $name)];
        $item->save();
        $backup->unsetRelation('items');
    }
}
