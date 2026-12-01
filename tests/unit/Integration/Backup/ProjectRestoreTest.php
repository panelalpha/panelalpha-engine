<?php

namespace Tests\Integration\Backup;

use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectRestore;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\Domain as DomainModel;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Backup;
use App\System\Project\Domain as DomainProject;
use App\System\Projects;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseCopyResult;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * The run that turns a provisioned account into a working copy of a backup:
 * the restore protocol records its own failure instead of throwing it, so the
 * copy must stop there rather than start and publish a half-restored project.
 */
class ProjectRestoreTest extends TestCase
{
    use InMemoryDatabase;

    public const string RESTORE_FAILURE = 'Restore failed: disk full';

    public const string SERVE_FAILURE = "WordPress uses database 'alice_other' as 'alice_wpuser', which the project does not own, so the copy would keep using it.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    /** The restored files carry the source account's owner, so they are handed over before anything starts. */
    public function test_a_restored_copy_is_handed_to_its_account_then_started_published_and_completed(): void
    {
        [$source, $target, $record] = $this->copyOfAlice();
        $system = new RestoreRecordingSystem(restoreFails: false);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame([
            'provision:bob',
            'restoreInto:bob',
            'restoreAccountConfig:bob',
            'fixPermissions:bob',
            'repointCopiedRunFile:bob:alice',
            'adoptCopiedEnvVars:bob:alice',
            'adoptCopiedAppCredentials:bob:alice',
            'repointCopiedAppFiles:bob:alice',
            'renameCopiedDatabaseLogins:bob:',
            'syncGeneratedProxyRules:bob',
            'createDomain:bob.example.test',
            'pointRestoredContainerSiteAtItself:bob:alice.example.test',
        ], $system->steps);
        $target->refresh();
        $this->assertSame('completed', $target->asyncStatus()['restore']);
        $this->assertSame('active', $target->status);
    }

    /** A backup taken before backups held ~/.panelalpha: the source's account still has it, as it is now. */
    public function test_a_backup_from_before_backups_held_the_account_config_takes_it_from_the_source_account(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(items: []);
        $system = new RestoreRecordingSystem(restoreFails: false);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame(
            ['restoreInto:bob', 'restoreAccountConfig:bob', 'copyAccountConfigFrom:bob:alice', 'fixPermissions:bob'],
            array_slice($system->steps, 1, 4),
        );
        $this->assertSame('completed', $target->fresh()->asyncStatus()['restore']);
    }

    /** A manifest and no account config: the account had no ~/.panelalpha when the backup was taken. */
    public function test_a_backup_of_an_account_without_config_brings_none(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(items: ['manifest']);
        $system = new RestoreRecordingSystem(restoreFails: false);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame(['restoreInto:bob', 'restoreAccountConfig:bob', 'fixPermissions:bob'], array_slice($system->steps, 1, 3));
    }

    /** Left as a failed deploy leaves a project, so it is not stuck pending and can be inspected or deleted. */
    public function test_a_backup_restore_that_failed_fails_the_copy_and_publishes_nothing(): void
    {
        [$source, $target, $record] = $this->copyOfAlice();
        $system = new RestoreRecordingSystem(restoreFails: true);

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);
            $this->fail('A failed backup restore must fail the copy.');
        } catch (RuntimeException $e) {
            $this->assertSame(self::RESTORE_FAILURE, $e->getMessage());
        }

        $this->assertSame(['provision:bob', 'restoreInto:bob'], $system->steps);
        $target->refresh();
        $this->assertSame('failed', $target->asyncStatus()['restore']);
        $this->assertSame(self::RESTORE_FAILURE, $target->getDetails()['error']);
        $this->assertSame('failed', $target->getDetails()['deployment_status']);
        $this->assertSame('active', $target->status);
    }

    /**
     * A PHP hosting copy gets its own databases and users before the dumps are loaded, then its site is served from its
     * own domain with its WordPress pointed at them, the same step a project copy runs.
     */
    public function test_a_php_hosting_copy_gets_databases_and_logins_of_its_own_then_its_site_is_served(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(template: 'default', databases: ['alice_wp']);
        MysqlUser::create(['user_id' => $source->id, 'user' => 'alice_wpuser']);
        $mysql = new RecordingMysql();
        $mysql->grants = ['alice_wpuser' => ['alice_wp' => 'ALL PRIVILEGES']];
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: $mysql);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame([
            'provision:bob',
            'restoreInto:bob',
            'serveRestoredSite:alice:bob:alice_wp=bob_wp:alice_wpuser=bob_wpuser',
            'syncGeneratedProxyRules:bob',
            'createDomain:bob.example.test',
        ], $system->steps);
        $calls = $mysql->recorded();
        $this->assertSame(['createDatabase', 'bob_wp'], $calls[0]);
        $this->assertSame(['createUser', 'bob_wpuser'], array_slice($calls[1], 0, 2));
        $this->assertNotSame('', (string) $calls[1][2], 'the login gets a password of its own');
        $this->assertSame(['updatePrivileges', 'bob_wpuser', 'bob_wp', 'ALL PRIVILEGES'], $calls[2]);
        $this->assertTrue(MysqlDatabase::query()->where('user_id', $target->id)->where('database', 'bob_wp')->exists());
        $this->assertTrue(MysqlUser::query()->where('user_id', $target->id)->where('user', 'bob_wpuser')->exists());
        $this->assertSame('completed', $target->fresh()->asyncStatus()['restore']);
    }

    /** A WordPress the copy cannot point at its own database must not be published still signing in to the source's. */
    public function test_a_php_hosting_copy_whose_site_cannot_be_pointed_at_itself_fails_unpublished(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(template: 'default', databases: ['alice_wp']);
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql(), serveFails: true);

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);
            $this->fail('A site that cannot be pointed at itself must fail the copy.');
        } catch (RuntimeException $e) {
            $this->assertSame(self::SERVE_FAILURE, $e->getMessage());
        }

        $this->assertNotContains('createDomain:bob.example.test', $system->steps);
        $target->refresh();
        $this->assertSame('failed', $target->asyncStatus()['restore']);
        $this->assertSame(self::SERVE_FAILURE, $target->getDetails()['error']);
        $this->assertSame('active', $target->status, 'a failed copy can be deleted');
    }

    /** A name taken since the call would be recorded as the new project's and dropped with it, so nothing is created. */
    public function test_a_database_name_taken_since_the_call_fails_the_copy_before_anything_is_created(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(template: 'default', databases: ['alice_wp']);
        $mysql = new RecordingMysql();
        $mysql->existingDatabases = ['bob_wp'];
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: $mysql);

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);
            $this->fail('A taken name must fail the copy.');
        } catch (RuntimeException $e) {
            $this->assertSame("The new project's database would be named 'bob_wp', which already exists.", $e->getMessage());
        }

        $this->assertSame(['provision:bob'], $system->steps);
        $this->assertSame([], $mysql->recorded());
        $this->assertSame('failed', $target->fresh()->asyncStatus()['restore']);
    }

    /**
     * A container backup's other database gets the new prefix, and its login keeps its password under the new name, so
     * the restored files only need the names changed.
     */
    public function test_a_container_copys_other_database_keeps_its_logins_password_under_the_new_names(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app', 'alice_shop']);
        MysqlUser::create(['user_id' => $source->id, 'user' => 'alice_shopuser']);
        $mysql = new RecordingMysql();
        $mysql->grants = ['alice_shopuser' => ['alice_shop' => 'SELECT, INSERT, UPDATE, DELETE']];
        $mysql->nativeHashes = ['alice_shopuser' => '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'];
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: $mysql);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame([
            ['createDatabase', 'bob_shop'],
            ['createUserFromNativeHash', 'bob_shopuser', '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'],
            ['updatePrivileges', 'bob_shopuser', 'bob_shop', 'SELECT, INSERT, UPDATE, DELETE'],
        ], $mysql->recorded());
        $this->assertContains('renameCopiedDatabaseLogins:bob:alice_shop=bob_shop,alice_shopuser=bob_shopuser', $system->steps);
        $this->assertTrue(MysqlUser::query()->where('user_id', $target->id)->where('user', 'bob_shopuser')->exists());
        $this->assertSame('completed', $target->fresh()->asyncStatus()['restore']);
    }

    /**
     * @param  list<string>  $databases  the databases the backup holds
     * @param  list<string>  $items  the items it holds beside its files, volumes and databases
     * @return array{0: User, 1: User, 2: BackupRecord}
     */
    private function copyOfAlice(string $template = 'dind', array $databases = [], array $items = ['config', 'manifest']): array
    {
        $source = $this->makeUser('alice', ['template' => $template, 'mysql_prefix' => 'alice_'], 'alice.example.test');
        $target = $this->makeUser('bob', ['template' => $template, 'mysql_prefix' => 'bob_']);
        $target->status = 'pending';
        $target->mergeAsyncStatus(['restore' => 'pending']);
        $target->save();
        $this->makeMainDomain($target, 'bob.example.test');

        $container = new BackupContainer();
        $container->name = 'store-'.bin2hex(random_bytes(4));
        $container->driver = 'local';
        $container->location = '/tmp/backups';
        $container->credentials = null;
        $container->save();

        $record = BackupRecord::prepare($source, $container, 'api');
        $record->setBackupStatus('completed');
        $record->save();
        foreach ($databases as $name) {
            $item = new BackupItem();
            $item->backup_id = $record->id;
            $item->remote_path = "alice/{$record->id}/database-{$name}.sql.gz";
            $item->size_bytes = 1;
            $item->details = ['type' => 'database', 'name' => $name, 'sha256' => hash('sha256', $name)];
            $item->save();
        }
        foreach ($items as $type) {
            $item = new BackupItem();
            $item->backup_id = $record->id;
            $item->remote_path = "alice/{$record->id}/{$type}";
            $item->size_bytes = 1;
            $item->details = ['type' => $type, 'name' => $type, 'sha256' => hash('sha256', $type)];
            $item->save();
        }

        return [$source, $target, $record->fresh(['items'])];
    }
}

/** Hands out projects that record each step of the copy instead of touching a host. */
class RestoreRecordingSystem extends System
{
    /** @var list<string> */
    public array $steps = [];

    public function __construct(
        public readonly bool $restoreFails,
        private readonly ?Mysql $mysql = null,
        public readonly bool $serveFails = false,
    ) {}

    public function project(User $model): Project
    {
        return new RestoreRecordingProject($this, $model);
    }

    public function mysql(): Mysql
    {
        return $this->mysql ?? parent::mysql();
    }

    public function projects(): Projects
    {
        return new class ($this) extends Projects
        {
            public function __construct(private readonly RestoreRecordingSystem $recorder)
            {
                parent::__construct($recorder);
            }

            public function serveRestoredSite(User $source, User $copy, DatabaseCopyResult $databases): void
            {
                $this->recorder->steps[] = 'serveRestoredSite:'.$source->username.':'.$copy->username.':'
                    .RestoreRecordingProject::pairs($databases->databases).':'.RestoreRecordingProject::pairs($databases->users);
                if ($this->recorder->serveFails) {
                    throw new RuntimeException(ProjectRestoreTest::SERVE_FAILURE);
                }
            }

            public function pointRestoredContainerSiteAtItself(User $copy, array $knownHosts): void
            {
                $this->recorder->steps[] = 'pointRestoredContainerSiteAtItself:'.$copy->username.':'.implode(',', $knownHosts);
            }
        };
    }
}

class RestoreRecordingProject extends Project
{
    public function __construct(private readonly RestoreRecordingSystem $recorder, User $model)
    {
        parent::__construct($recorder, $model);
    }

    /** @param array<string, string> $names */
    public static function pairs(array $names): string
    {
        return implode(',', array_map(static fn (string $from, string $to): string => "{$from}={$to}", array_keys($names), $names));
    }

    public function provision(): void
    {
        $this->recorder->steps[] = 'provision:'.$this->username();
    }

    public function backup(BackupRecord $record): Backup
    {
        return new class ($this, $record, $this->recorder) extends Backup
        {
            public function __construct(Project $project, BackupRecord $record, private readonly RestoreRecordingSystem $recorder)
            {
                parent::__construct($project, $record);
            }

            public function restoreInto(Project $target): void
            {
                $this->recorder->steps[] = 'restoreInto:'.$target->username();
                if ($this->recorder->restoreFails) {
                    $target->model()->markRestoreFailed(ProjectRestoreTest::RESTORE_FAILURE);
                }
            }
        };
    }

    public function restoreAccountConfig(BackupRecord $record): bool
    {
        $this->recorder->steps[] = 'restoreAccountConfig:'.$this->username();

        return $record->accountConfigItem() !== null;
    }

    public function copyAccountConfigFrom(Project $source): void
    {
        $this->recorder->steps[] = 'copyAccountConfigFrom:'.$this->username().':'.$source->username();
    }

    public function fixPermissions(): void
    {
        $this->recorder->steps[] = 'fixPermissions:'.$this->username();
    }

    public function repointCopiedRunFile(User $source, ?string $path = null): void
    {
        $this->recorder->steps[] = 'repointCopiedRunFile:'.$this->username().':'.$source->username;
    }

    public function adoptCopiedEnvVars(User $source): void
    {
        $this->recorder->steps[] = 'adoptCopiedEnvVars:'.$this->username().':'.$source->username;
    }

    public function adoptCopiedAppCredentials(User $source): void
    {
        $this->recorder->steps[] = 'adoptCopiedAppCredentials:'.$this->username().':'.$source->username;
    }

    public function repointCopiedAppFiles(User $source): void
    {
        $this->recorder->steps[] = 'repointCopiedAppFiles:'.$this->username().':'.$source->username;
    }

    public function renameCopiedDatabaseLogins(array $names): void
    {
        $this->recorder->steps[] = 'renameCopiedDatabaseLogins:'.$this->username().':'.self::pairs($names);
    }

    public function hasUserApp(): bool
    {
        return false;
    }

    public function syncGeneratedProxyRules(): void
    {
        $this->recorder->steps[] = 'syncGeneratedProxyRules:'.$this->username();
    }

    public function domain(DomainModel $domainModel): DomainProject
    {
        $recorder = $this->recorder;

        return new class ($this, $domainModel, $recorder) extends DomainProject
        {
            public function __construct(Project $project, private readonly DomainModel $domain, private readonly RestoreRecordingSystem $recorder)
            {
                parent::__construct($project, $domain);
            }

            public function create(): void
            {
                $this->recorder->steps[] = 'createDomain:'.$this->domain->domain;
            }
        };
    }
}
