<?php

namespace Tests\Integration\Backup;

use App\Exceptions\ProblemException;
use App\Lib\Backup\ManifestKey\ManifestEncryption;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Stored\StoredProject;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectRestore;
use App\Lib\Task\CodedFailure;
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
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\CopiedFrom;
use App\System\Project\Domain as DomainProject;
use App\System\Project\PhpHosting\CopiedSite;
use App\System\Projects;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseCopyResult;
use RuntimeException;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * The run that turns a provisioned account into a working copy of a backup:
 * the restore protocol records its own failure instead of throwing it, so the
 * copy must stop there rather than start and publish a half-restored project.
 * What the restored files name of the source comes from the backup's manifest,
 * the source as it was backed up, and from the source as it is now without one.
 */
class ProjectRestoreTest extends TestCase
{
    use InMemoryDatabase;

    private FakeStorage $store;

    public const string RESTORE_FAILURE = 'Restore failed: disk full';

    public const string SERVE_FAILURE = "WordPress uses database 'alice_other' as 'alice_wpuser', which the project does not own, so the copy would keep using it.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->store = new FakeStorage;
        $this->app->instance(StoredBackups::class, new StoredBackups(fn (): FakeStorage => $this->store, new FixedManifestKeys));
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
            'repointRunFileCopiedFrom:bob:as backed up:-',
            'adoptEnvVarsCopiedFrom:bob:as backed up:-',
            'adoptAppCredentialsCopiedFrom:bob:as backed up:-',
            'repointAppFilesCopiedFrom:bob:as backed up:-',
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
        [$source, $target, $record] = $this->copyOfAlice(template: 'default', databases: ['alice_wp'], manifest: ['mysql' => ['users' => [
            ['name' => 'alice_wpuser', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*'.str_repeat('C', 40)], 'grants' => ['alice_wp' => 'ALL PRIVILEGES']],
        ]]]);
        $mysql = new RecordingMysql();
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: $mysql);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame([
            'provision:bob',
            'restoreInto:bob',
            'serveSiteCopiedFrom:alice.example.test:/alice.example.test/public_html:/home/alice:bob:alice_wp=bob_wp:alice_wpuser=bob_wpuser',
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
            $this->assertSame(
                "The new project's database would be named 'bob_wp', which already exists. Every database and database user "
                ."restored from the backup is renamed to start with the new project's prefix 'bob_', which comes from the "
                .'project name, so use a project name for which none of these names is taken yet.',
                $e->getMessage(),
            );
        }

        $this->assertSame(['provision:bob'], $system->steps);
        $this->assertSame([], $mysql->recorded());
        $this->assertSame('failed', $target->fresh()->asyncStatus()['restore']);
    }

    /**
     * A container backup's other database gets the new prefix, and its login keeps the password and grants it had when
     * the backup was taken under the new name, so the restored files only need the names changed.
     */
    public function test_a_container_copys_other_database_keeps_its_logins_password_under_the_new_names(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app', 'alice_shop'], manifest: ['mysql' => ['users' => [
            ['name' => 'alice_shopuser', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19'], 'grants' => ['alice_shop' => 'SELECT, INSERT, UPDATE, DELETE']],
        ]]]);
        MysqlUser::create(['user_id' => $source->id, 'user' => 'alice_shopuser']);
        $mysql = new RecordingMysql();
        $mysql->grants = ['alice_shopuser' => ['alice_shop' => 'SELECT']];
        $mysql->nativeHashes = ['alice_shopuser' => '*'.str_repeat('D', 40)];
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

    /** A sidecar login carried for its own database also keeps what it held on the application database. */
    public function test_a_carried_login_keeps_its_grant_on_the_application_database(): void
    {
        $manifest = self::appDatabaseBackedUp('backed-up');
        $manifest['mysql']['users'][] = [
            'name' => 'alice_sideu',
            'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*'.str_repeat('E', 40)],
            'grants' => ['alice_app' => 'SELECT', 'alice_side' => 'ALL PRIVILEGES'],
        ];
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app', 'alice_side'], manifest: $manifest);
        MysqlUser::create(['user_id' => $source->id, 'user' => 'alice_sideu']);
        $mysql = new RecordingMysql();
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: $mysql);

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $granted = array_values(array_filter($mysql->recorded(), static fn (array $call): bool => $call[0] === 'updatePrivileges' && $call[1] === 'bob_sideu'));
        $this->assertEqualsCanonicalizing([
            ['updatePrivileges', 'bob_sideu', 'bob_side', 'ALL PRIVILEGES'],
            ['updatePrivileges', 'bob_sideu', 'bob_app', 'SELECT'],
        ], $granted);
        $this->assertContains(['createUserFromNativeHash', 'bob_sideu', '*'.str_repeat('E', 40)], $mysql->recorded());
        $this->assertSame('completed', $target->fresh()->asyncStatus()['restore']);
    }

    /** The application database password changed after the backup: the restored files hold the one the manifest names. */
    public function test_the_files_are_repointed_from_the_app_database_password_they_were_backed_up_with(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app'], manifest: self::appDatabaseBackedUp('backed-up'));
        $this->changeAppDatabasePassword($source, 'changed-since');
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql());

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame([
            'repointRunFileCopiedFrom:bob:as backed up:backed-up',
            'adoptEnvVarsCopiedFrom:bob:as backed up:backed-up',
            'adoptAppCredentialsCopiedFrom:bob:as backed up:backed-up',
            'repointAppFilesCopiedFrom:bob:as backed up:backed-up',
        ], self::repointed($system->steps));
        $this->assertTrue(MysqlDatabase::query()->where('user_id', $target->id)->where('database', 'bob_app')->exists());
        $this->assertSame('completed', $target->fresh()->asyncStatus()['restore']);
    }

    /** A backup taken before backups held a manifest names the project as it is now, which is all there is to read. */
    public function test_a_backup_without_a_manifest_is_repointed_from_the_project_as_it_is_now(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app'], items: ['config']);
        $this->changeAppDatabasePassword($source, 'changed-since');
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql());

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertSame([
            'repointRunFileCopiedFrom:bob:as now:changed-since',
            'adoptEnvVarsCopiedFrom:bob:as now:changed-since',
            'adoptAppCredentialsCopiedFrom:bob:as now:changed-since',
            'repointAppFilesCopiedFrom:bob:as now:changed-since',
        ], self::repointed($system->steps));
        $this->assertSame([], $this->store->calls, 'nothing is read from the store before the restore itself');
    }

    public function test_a_manifest_that_could_not_describe_the_environment_is_read_from_the_project_as_it_is_now(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app'], manifest: [
            ...self::appDatabaseBackedUp('backed-up'),
            'incomplete' => [['section' => 'environment', 'error' => 'details unreadable']],
        ]);
        $this->changeAppDatabasePassword($source, 'changed-since');
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql());

        (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);

        $this->assertContains('repointRunFileCopiedFrom:bob:as now:changed-since', $system->steps);
    }

    /** The secret values the restored files hold cannot be read, so the project made would not reach its database. */
    public function test_a_queued_restore_whose_manifest_needs_a_key_this_engine_does_not_hold_fails_with_its_code(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app'], manifest: self::appDatabaseBackedUp('backed-up'), sealedWith: 7);
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql());

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record, $target);
            $this->fail('A manifest this engine cannot open must fail the restore.');
        } catch (CodedFailure $e) {
            $this->assertSame('backup_key_mismatch', $e->errorCode);
            $this->assertSame(['key_fingerprint' => FixedManifestKeys::key(7)->fingerprint()], $e->facts);
        }

        $this->assertSame([], $system->steps);
        $this->assertSame('failed', $target->fresh()->asyncStatus()['restore']);
    }

    public function test_a_restore_into_from_a_manifest_this_engine_cannot_open_is_refused_before_a_project_is_made(): void
    {
        [$source, , $record] = $this->copyOfAlice(databases: ['alice_app'], manifest: self::appDatabaseBackedUp('backed-up'), sealedWith: 7);
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql());

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->queue($source, $record, NewProjectInput::fromArray(['username' => 'carol']));
            $this->fail('A manifest this engine cannot open must be refused.');
        } catch (ProblemException $e) {
            $this->assertSame(ProblemException::STATUS_CONFLICT, $e->status);
            $this->assertSame('backup_key_mismatch', $e->problems[0]['code']);
            $this->assertSame(FixedManifestKeys::key(7)->fingerprint(), $e->problems[0]['key_fingerprint']);
        }

        $this->assertNull(User::findByUsername('carol'));
    }

    public function test_a_manifest_the_store_holds_in_place_of_the_one_the_backup_wrote_is_refused(): void
    {
        [$source, $target, $record] = $this->copyOfAlice(databases: ['alice_app'], manifest: self::appDatabaseBackedUp('backed-up'));
        $item = $record->manifestItem();
        $item->details = [...$item->details, 'sha256' => str_repeat('0', 64)];
        $item->save();
        $system = new RestoreRecordingSystem(restoreFails: false, mysql: new RecordingMysql());

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->restore($source, $record->fresh(['items']), $target);
            $this->fail('A manifest that is not the one the backup wrote must be refused.');
        } catch (ProblemException $e) {
            $this->assertSame('checksum_mismatch', $e->problems[0]['code']);
        }

        $this->assertSame([], $system->steps);
        $this->assertSame('failed', $target->fresh()->asyncStatus()['restore']);
    }

    /** @return array<string, mixed> */
    private static function appDatabaseBackedUp(string $password): array
    {
        return [
            'mysql' => ['app_database' => 'alice_app', 'users' => [
                ['name' => 'alice_app', 'sign_in' => ['plugin' => 'mysql_native_password', 'authentication_string' => '*'.str_repeat('A', 40)], 'grants' => ['alice_app' => 'ALL PRIVILEGES']],
            ]],
            'environment' => ['app_database_password' => $password],
        ];
    }

    private function changeAppDatabasePassword(User $source, string $password): void
    {
        MysqlDatabase::create(['user_id' => $source->id, 'database' => 'alice_app']);
        $source->setDetails([AppDatabase::PASSWORD_DETAIL => $password]);
        $source->save();
    }

    /**
     * @param  list<string>  $steps
     * @return list<string>
     */
    private static function repointed(array $steps): array
    {
        return array_values(array_filter($steps, static fn (string $step): bool => str_contains($step, 'CopiedFrom:')));
    }

    /**
     * @param  list<string>  $databases  the databases the backup holds
     * @param  list<string>  $items  the items it holds beside its files, volumes and databases
     * @param  array<string, mixed>  $manifest  what its manifest says beside alice's name, address and databases
     * @param  ?int  $sealedWith  the byte of the backup key its secret values are sealed with, which this engine does not hold
     * @return array{0: User, 1: User, 2: BackupRecord}
     */
    private function copyOfAlice(
        string $template = 'dind',
        array $databases = [],
        array $items = ['config', 'manifest'],
        array $manifest = [],
        ?int $sealedWith = null,
    ): array {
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
            $content = $type === 'manifest' ? $this->aliceAsBackedUp($record->id, $template, $databases, $manifest, $sealedWith) : $type;
            $this->store->objects[$item->remote_path] = $content;
            $item->details = ['type' => $type, 'name' => $type, 'sha256' => hash('sha256', $content)];
            $item->save();
        }
        $this->store->calls = [];

        return [$source, $target, $record->fresh(['items'])];
    }

    /**
     * @param  list<string>  $databases
     * @param  array<string, mixed>  $changes
     */
    private function aliceAsBackedUp(int $backupId, string $template, array $databases, array $changes, ?int $sealedWith): string
    {
        $document = StoredManifestFixture::backup($changes, StoredManifestFixture::container([
            'backup' => ['id' => $backupId],
            'project' => [
                'username' => 'alice', 'runtime' => $template === 'dind' ? 'container' : 'php_hosting', 'template' => $template,
                'domain' => 'alice.example.test', 'main_domain' => 'alice.example.test', 'public_url' => 'https://alice.example.test',
                'home_dir' => '/home/alice',
            ],
            'mysql' => ['prefix' => 'alice_', 'databases' => $databases, 'app_database' => null, 'users' => []],
            'environment' => [],
            'deploy' => ['snapshot' => []],
            'domains' => [['domain' => 'alice.example.test', 'type' => 'main', 'details' => [], 'certificate' => ['kind' => 'none']]],
            'items' => [],
        ]));
        $document['backup']['id'] = $backupId;
        if ($sealedWith !== null) {
            $document = ManifestEncryption::seal($document, FixedManifestKeys::key($sealedWith));
        }

        return StoredManifestFixture::json($document);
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

            public function serveSiteCopiedFrom(CopiedSite $source, User $copy, DatabaseCopyResult $databases): void
            {
                $this->recorder->steps[] = 'serveSiteCopiedFrom:'.$source->domain.':'.$source->documentRoot.':'.$source->home.':'.$copy->username.':'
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

    /** Which reading of the source the files are repointed from, and the application database password it names. */
    public static function origin(CopiedFrom $source): string
    {
        return ($source instanceof StoredProject ? 'as backed up' : 'as now').':'.($source->appDatabase()['password'] ?? '-');
    }

    public function repointRunFileCopiedFrom(CopiedFrom $source, ?string $path = null): void
    {
        $this->recorder->steps[] = 'repointRunFileCopiedFrom:'.$this->username().':'.self::origin($source);
    }

    public function adoptEnvVarsCopiedFrom(CopiedFrom $source): void
    {
        $this->recorder->steps[] = 'adoptEnvVarsCopiedFrom:'.$this->username().':'.self::origin($source);
    }

    public function adoptAppCredentialsCopiedFrom(CopiedFrom $source): void
    {
        $this->recorder->steps[] = 'adoptAppCredentialsCopiedFrom:'.$this->username().':'.self::origin($source);
    }

    public function repointAppFilesCopiedFrom(CopiedFrom $source): void
    {
        $this->recorder->steps[] = 'repointAppFilesCopiedFrom:'.$this->username().':'.self::origin($source);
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

            public function create(bool $renderOnHost = true): void
            {
                $this->recorder->steps[] = 'createDomain:'.$this->domain->domain;
            }
        };
    }
}
