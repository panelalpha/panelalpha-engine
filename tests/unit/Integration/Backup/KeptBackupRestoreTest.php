<?php

namespace Tests\Integration\Backup;

use App\Exceptions\ProblemException;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProjectRestore;
use App\Lib\Project\Restore\KeptBackupSource;
use App\Models\Backup as BackupRecord;
use App\Models\Domain as DomainModel;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Backup;
use App\System\Project\Backup\RestoreCopy;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\CopiedFrom;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\Domain as DomainProject;
use App\System\Project\PhpHosting\CopiedSite;
use App\System\Projects;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseCopyResult;
use Illuminate\Support\Facades\Crypt;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\Support\KeptBackupFixture;
use Tests\Support\RecordingMysql;
use Tests\Support\SignInRecordingMysql;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/** A kept backup restored into a new project reads the source from its record, never from the MySQL server. */
class KeptBackupRestoreTest extends TestCase
{
    use InMemoryDatabase;
    use KeptBackupFixture;

    private const APP_HASH = '*6C8989366EAF75BB670AD8EA7A7FC1176A95CEF4';

    private const EXTRA_HASH = '*2470C0C06DEE42FD1618BB99005ADCA2EC9D1E19';

    private FakeStorage $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->store = new FakeStorage;
        $this->app->instance(StoredBackups::class, new StoredBackups(fn (): FakeStorage => $this->store, new FixedManifestKeys));
    }

    public function test_a_kept_container_backup_answers_what_the_project_was(): void
    {
        $source = KeptBackupSource::of($this->keptShop(), new System);

        $this->assertSame('shop', $source->username());
        $this->assertTrue($source->runsInContainers());
        $this->assertSame('dind', $source->template());
        $this->assertSame('shop_', $source->mysqlPrefix());
        $this->assertSame(['shop_app', 'shop_extra'], $source->databases());
        $this->assertSame(['shop_app', 'shop_extra', 'shop_socket'], $source->mysqlUsers());
        $this->assertSame(['shop_extra' => 'SELECT, INSERT, UPDATE, DELETE'], $source->grantsOf('shop_extra'));
        $this->assertSame([], $source->grantsOf('nobody'));
        $this->assertSame(self::EXTRA_HASH, $source->nativePasswordHash('shop_extra'));
        $this->assertNull($source->nativePasswordHash('shop_socket'), 'a login that signed in another way');
        $this->assertTrue($source->ownsAppDatabase());
        $this->assertSame(['deploy_strategy' => 'node', 'git_branch' => 'main'], $source->deploySnapshot());
    }

    /** The deleted project brought back under its name derives the secrets it had, so its app reads what it encrypted. */
    public function test_a_project_restored_under_the_deleted_ones_name_takes_its_salt_and_keeps_its_secrets(): void
    {
        $salt = AccountSecrets::newProjectDetails();
        $source = KeptBackupSource::of($this->keptShop(details: $salt), new System);

        $restored = $source->secretsDetails('shop');

        $this->assertSame($salt, $restored);
        foreach ([AccountSecrets::INSTANCE_SECRET, AccountSecrets::SECRET_KEY_BASE] as $purpose) {
            $this->assertSame(AccountSecrets::ofAccount('shop', $salt, $purpose), AccountSecrets::ofAccount('shop', $restored, $purpose));
        }
    }

    public function test_a_project_restored_from_a_backup_taken_before_salts_derives_the_old_values_under_its_name(): void
    {
        $source = KeptBackupSource::of($this->keptShop(), new System);

        $restored = $source->secretsDetails('shop');

        $this->assertSame([AccountSecrets::SALT_DETAIL => null], $restored);
        $this->assertSame(
            hash_hmac('sha256', AccountSecrets::INSTANCE_SECRET.':shop', (string) config('app.key')),
            AccountSecrets::ofAccount('shop', $restored, AccountSecrets::INSTANCE_SECRET),
        );
    }

    /** Under another name no salt gives the old values of that name, which a project deleted under it once had. */
    public function test_a_project_restored_under_another_name_from_a_backup_taken_before_salts_keeps_a_salt_of_its_own(): void
    {
        $this->assertSame([], KeptBackupSource::of($this->keptShop(), new System)->secretsDetails('shop2'));
    }

    /** The files a container copy restores name the deleted project; its record says how, with its secrets opened. */
    public function test_the_restored_files_are_repointed_from_the_record(): void
    {
        $system = new KeptRestoreRecordingSystem(new RecordingMysql);
        $target = $this->makeUser('bob', ['template' => 'dind', 'mysql_prefix' => 'bob_']);

        KeptBackupSource::of($this->keptShop(), $system)->repointCopiedFiles($system->project($target));

        $this->assertSame([
            'repointRunFileCopiedFrom:bob',
            'adoptEnvVarsCopiedFrom:bob',
            'adoptAppCredentialsCopiedFrom:bob',
            'repointAppFilesCopiedFrom:bob',
        ], $system->steps);
        $from = $system->copiedFrom;
        $this->assertInstanceOf(CopiedFrom::class, $from);
        $this->assertSame([1201, 1202, '/home/shop'], [$from->uid(), $from->gid(), $from->homeDir()]);
        $this->assertSame('https://shop.example.test', $from->publicUrl());
        $this->assertSame(['shop_app', 'shop_app', 's3cret-db'], [
            $from->appDatabase()['database'] ?? null,
            $from->appDatabase()['username'] ?? null,
            $from->appDatabase()['password'] ?? null,
        ]);
        $this->assertSame(['API_KEY' => 'hunter2'], $from->details()['env_vars']);
        $this->assertSame(['username' => 'admin', 'password' => 'p4ss'], $from->appCredentials());
    }

    /** The server no longer has the deleted project's users: the other database's login comes from the recorded hash. */
    public function test_a_kept_container_backup_is_restored_without_asking_the_server_about_its_users(): void
    {
        $record = $this->keptShop(withSocketLogin: false);
        $mysql = new RecordingMysql;
        $system = new KeptRestoreRecordingSystem($mysql);
        $target = $this->target('bob', 'dind');

        (new ProjectRestore($system, app(ProjectCreator::class)))->restoreFrom(KeptBackupSource::of($record, $system), $record, $target);

        $this->assertSame([
            'provision:bob',
            'keptBackup:bob:shop_',
            'restoreAccountConfig:bob',
            'fixPermissions:bob',
            'repointRunFileCopiedFrom:bob',
            'adoptEnvVarsCopiedFrom:bob',
            'adoptAppCredentialsCopiedFrom:bob',
            'repointAppFilesCopiedFrom:bob',
            'renameCopiedDatabaseLogins:bob:shop_extra=bob_extra',
            'syncGeneratedProxyRules:bob',
            'createDomain:bob.example.test',
            'pointRestoredContainerSiteAtItself:bob:shop.example.test',
        ], $system->steps);
        $calls = $mysql->recorded();
        $this->assertContains(['createDatabase', 'bob_app'], $calls, 'the new project gets an application database of its own');
        $this->assertContains(['createDatabase', 'bob_extra'], $calls);
        $this->assertContains(['createUserFromNativeHash', 'bob_extra', self::EXTRA_HASH], $calls);
        $this->assertContains(['updatePrivileges', 'bob_extra', 'bob_extra', 'SELECT, INSERT, UPDATE, DELETE'], $calls);
        $this->assertTrue(MysqlUser::query()->where('user_id', $target->id)->where('user', 'bob_extra')->exists());
        $this->assertSame('completed', $target->fresh()?->asyncStatus()['restore']);
        $this->assertNotNull(BackupRecord::query()->kept()->find($record->id), 'the kept backup stays');
    }

    /** Every MySQL user is made again with a password of its own and the grants the record holds; the site is served as the record says. */
    public function test_a_kept_php_hosting_backup_makes_its_users_again_and_serves_its_site(): void
    {
        $record = $this->keptBlog();
        $mysql = new RecordingMysql;
        $system = new KeptRestoreRecordingSystem($mysql);
        $target = $this->target('bob', 'default');

        (new ProjectRestore($system, app(ProjectCreator::class)))->restoreFrom(KeptBackupSource::of($record, $system), $record, $target);

        $this->assertSame([
            'provision:bob',
            'keptBackup:bob:blog_',
            'serveSiteCopiedFrom:bob:blog_wp=bob_wp:blog_wpuser=bob_wpuser',
            'syncGeneratedProxyRules:bob',
            'createDomain:bob.example.test',
        ], $system->steps);
        $site = $system->copiedSite;
        $this->assertInstanceOf(CopiedSite::class, $site);
        $this->assertSame('blog.example.test', $site->domain);
        $this->assertSame('/blog.example.test/public_html', $site->documentRoot);
        $this->assertSame(rtrim($system->projectHomeDirPath('blog'), '/'), $site->home);
        $this->assertSame($site->home.'/blog.example.test/public_html/wp', $site->installPath);
        $calls = $mysql->recorded();
        $this->assertSame(['createDatabase', 'bob_wp'], $calls[0]);
        $this->assertSame(['createUser', 'bob_wpuser'], array_slice($calls[1], 0, 2));
        $this->assertSame(['updatePrivileges', 'bob_wpuser', 'bob_wp', 'ALL PRIVILEGES'], $calls[2]);
    }

    /**
     * The files are laid out as the backup has them, for the main domain it had then; the record of the deleted project
     * names the domain it was switched to before the delete, where no WordPress was restored.
     */
    public function test_a_kept_php_hosting_backup_taken_before_a_main_domain_switch_serves_the_site_from_its_manifest(): void
    {
        $record = $this->keptBlog(mainDomainAtDelete: 'new.example.test');
        $system = new KeptRestoreRecordingSystem(new RecordingMysql);
        $target = $this->target('bob', 'default');

        (new ProjectRestore($system, app(ProjectCreator::class)))->restoreFrom(KeptBackupSource::of($record, $system), $record, $target);

        $site = $system->copiedSite;
        $this->assertInstanceOf(CopiedSite::class, $site);
        $this->assertSame('blog.example.test', $site->domain);
        $this->assertSame('/blog.example.test/public_html', $site->documentRoot, 'the site was looked for where the backup holds no files');
        $this->assertSame($site->home.'/blog.example.test/public_html/wp', $site->installPath);
    }

    /** The restore records its failure on the new project: nothing is put into an account whose files did not arrive. */
    public function test_a_kept_container_backup_whose_restore_failed_brings_no_account_config(): void
    {
        $record = $this->keptShop(withSocketLogin: false);
        $system = new KeptRestoreRecordingSystem(new RecordingMysql, restoreFails: true);
        $target = $this->target('bob', 'dind');

        try {
            (new ProjectRestore($system, app(ProjectCreator::class)))->restoreFrom(KeptBackupSource::of($record, $system), $record, $target);
            $this->fail('A failed backup restore must fail the copy.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Restore failed: disk full', $e->getMessage());
        }

        $this->assertSame(['provision:bob', 'keptBackup:bob:shop_'], $system->steps);
        $this->assertSame('failed', $target->fresh()?->asyncStatus()['restore']);
    }

    /** The account that held ~/.panelalpha went with the project, so nothing can bring it back for such a backup. */
    public function test_a_container_backup_taken_before_backups_held_the_account_config_is_refused(): void
    {
        $record = $this->keptShop(beforeAccountConfig: true);

        $this->assertRefused('backup_without_account_config', fn () => KeptBackupSource::of($record, new System));
    }

    /** A PHP hosting backup holds its ~/.panelalpha in the home archive, whenever it was taken. */
    public function test_a_php_hosting_backup_taken_before_backups_held_the_account_config_is_read(): void
    {
        $source = KeptBackupSource::of($this->keptBlog(beforeAccountConfig: true), new System);

        $this->assertFalse($source->runsInContainers());
    }

    public function test_a_backup_that_records_no_project_is_refused(): void
    {
        $record = $this->keptShop();
        $record->forceFill(['deleted_project' => null])->save();

        $this->assertRefused('backup_without_project_record', fn () => KeptBackupSource::of($record->fresh() ?? $record, new System));
    }

    public function test_a_record_written_in_a_later_format_is_refused(): void
    {
        $record = $this->keptShop();
        $record->forceFill(['deleted_project' => ['version' => 99] + (array) $record->deleted_project])->save();

        $this->assertRefused('backup_without_project_record', fn () => KeptBackupSource::of($record->fresh() ?? $record, new System));
    }

    public function test_a_backup_of_a_live_project_is_not_a_kept_one(): void
    {
        $user = $this->makeUser('live', ['template' => 'dind', 'mysql_prefix' => 'live_']);

        $this->assertRefused('backup_not_kept', fn () => KeptBackupSource::of($this->completedBackupOf($user), new System));
    }

    /** The hashes are sealed with the APP_KEY the project was deleted under. */
    public function test_hashes_sealed_with_another_app_key_are_refused(): void
    {
        $record = $this->keptShop();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        $this->assertRefused('backup_project_record_unreadable', fn () => KeptBackupSource::of(BackupRecord::query()->findOrFail($record->id), new System));
    }

    private function assertRefused(string $code, \Closure $read): void
    {
        try {
            $read();
            $this->fail("Expected the backup to be refused with {$code}.");
        } catch (ProblemException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame($code, $e->problems[0]['code']);
        }
    }

    /** @param  array<string, mixed>  $details  more of the project's details */
    private function keptShop(bool $withSocketLogin = true, bool $beforeAccountConfig = false, array $details = []): BackupRecord
    {
        $user = $this->makeUser('shop', [...$details,
            'template' => 'dind',
            'mysql_prefix' => 'shop_',
            'UID' => 1201,
            'GID' => 1202,
            'home_dir' => '/home/shop',
            'deploy_strategy' => 'node',
            'git_branch' => 'main',
            'env_vars' => ['API_KEY' => 'hunter2'],
            'app_credentials' => ['username' => 'admin', 'password' => 'p4ss'],
            AppDatabase::PASSWORD_DETAIL => 's3cret-db',
        ], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_app']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_extra']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_app']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_extra']);
        $mysql = new SignInRecordingMysql;
        $mysql->logins = [
            'shop_app' => ['plugin' => 'mysql_native_password', 'hash' => self::APP_HASH],
            'shop_extra' => ['plugin' => 'mysql_native_password', 'hash' => self::EXTRA_HASH],
        ];
        $mysql->grants = [
            'shop_app' => ['shop_app' => 'ALL PRIVILEGES'],
            'shop_extra' => ['shop_extra' => 'SELECT, INSERT, UPDATE, DELETE'],
        ];
        if ($withSocketLogin) {
            MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'shop_socket']);
            $mysql->logins['shop_socket'] = ['plugin' => 'unix_socket', 'hash' => null];
            $mysql->grants['shop_socket'] = ['shop_app' => 'SELECT'];
        }

        return $this->keptBackupOf($user, $mysql, ['shop_app', 'shop_extra'], $beforeAccountConfig);
    }

    /** @param  ?string  $mainDomainAtDelete  the main domain the project was switched to after the backup, before the delete */
    private function keptBlog(bool $beforeAccountConfig = false, ?string $mainDomainAtDelete = null): BackupRecord
    {
        $user = $this->makeUser('blog', ['template' => 'default', 'mysql_prefix' => 'blog_'], 'blog.example.test');
        if ($mainDomainAtDelete === null) {
            $this->makeMainDomain($user, 'blog.example.test');
        } else {
            DomainModel::query()->create(['user_id' => $user->id, 'domain' => 'blog.example.test', 'type' => 'addon', 'details' => ['document_root' => '/blog.example.test/public_html']]);
            $this->makeMainDomain($user, $mainDomainAtDelete);
        }
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'blog_wp']);
        MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'blog_wpuser']);
        $home = rtrim((new System)->projectHomeDirPath('blog'), '/');
        $user->forceFill(['app_path' => $home.'/blog.example.test/public_html/wp'])->save();
        $mysql = new SignInRecordingMysql;
        $mysql->logins = ['blog_wpuser' => ['plugin' => 'mysql_native_password', 'hash' => self::APP_HASH]];
        $mysql->grants = ['blog_wpuser' => ['blog_wp' => 'ALL PRIVILEGES']];

        $record = $this->keptBackupOf($user, $mysql, ['blog_wp'], $beforeAccountConfig);
        $this->storeManifestOf($record, StoredManifestFixture::backup([
            'backup' => ['id' => $record->id],
            'project' => [
                'username' => 'blog', 'domain' => 'blog.example.test', 'main_domain' => 'blog.example.test',
                'public_url' => 'https://blog.example.test', 'home_dir' => $home, 'app_path' => $home.'/blog.example.test/public_html/wp',
            ],
            'mysql' => ['prefix' => 'blog_', 'databases' => ['blog_wp'], 'app_database' => null, 'users' => []],
            'domains' => [['domain' => 'blog.example.test', 'type' => 'main', 'details' => ['document_root' => '/blog.example.test/public_html'], 'certificate' => ['kind' => 'none']]],
        ], StoredManifestFixture::wordPress()));

        return $record;
    }

    /** @param  array<string, mixed>  $document  the manifest.json the backup wrote to its store */
    private function storeManifestOf(BackupRecord $record, array $document): void
    {
        $item = $record->manifestItem();
        if ($item === null) {
            return;
        }
        $content = StoredManifestFixture::json($document);
        $this->store->objects[$item->remote_path] = $content;
        $item->details = [...$item->details, 'sha256' => hash('sha256', $content)];
        $item->save();
        $record->load('items');
    }

    private function target(string $username, string $template): User
    {
        $target = $this->makeUser($username, ['template' => $template, 'mysql_prefix' => $username.'_']);
        $target->status = 'pending';
        $target->mergeAsyncStatus(['restore' => 'pending']);
        $target->save();
        $this->makeMainDomain($target, $username.'.example.test');

        return $target;
    }
}

/** Projects that record each step of a restore from a kept backup instead of touching a host. */
class KeptRestoreRecordingSystem extends System
{
    /** @var list<string> */
    public array $steps = [];

    public ?CopiedFrom $copiedFrom = null;

    public ?CopiedSite $copiedSite = null;

    public function __construct(private readonly Mysql $recordingMysql, public readonly bool $restoreFails = false) {}

    public function project(User $model): Project
    {
        return new KeptRestoreRecordingProject($this, $model);
    }

    public function mysql(): Mysql
    {
        return $this->recordingMysql;
    }

    public function projects(): Projects
    {
        return new class($this) extends Projects
        {
            public function __construct(private readonly KeptRestoreRecordingSystem $recorder)
            {
                parent::__construct($recorder);
            }

            public function serveSiteCopiedFrom(CopiedSite $source, User $copy, DatabaseCopyResult $databases): void
            {
                $this->recorder->copiedSite = $source;
                $this->recorder->steps[] = 'serveSiteCopiedFrom:'.$copy->username.':'
                    .KeptRestoreRecordingProject::pairs($databases->databases).':'.KeptRestoreRecordingProject::pairs($databases->users);
            }

            public function pointRestoredContainerSiteAtItself(User $copy, array $knownHosts): void
            {
                $this->recorder->steps[] = 'pointRestoredContainerSiteAtItself:'.$copy->username.':'.implode(',', $knownHosts);
            }
        };
    }
}

class KeptRestoreRecordingProject extends Project
{
    public function __construct(private readonly KeptRestoreRecordingSystem $recorder, User $model)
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

    public function keptBackup(BackupRecord $record, string $sourcePrefix): Backup
    {
        return new class($this, $record, new RestoreCopy($sourcePrefix, $this), $this->recorder, $sourcePrefix) extends Backup
        {
            public function __construct(
                private readonly Project $target,
                BackupRecord $record,
                RestoreCopy $copy,
                private readonly KeptRestoreRecordingSystem $recorder,
                private readonly string $sourcePrefix,
            ) {
                parent::__construct($target, $record, copy: $copy);
            }

            public function restore(array $only = [], array $exclude = [], bool $deleteExistingFiles = true): array
            {
                $this->recorder->steps[] = 'keptBackup:'.$this->target->username().':'.$this->sourcePrefix;
                if ($this->recorder->restoreFails) {
                    $this->target->model()->markRestoreFailed('Restore failed: disk full');
                }

                return [];
            }
        };
    }

    public function restoreAccountConfig(BackupRecord $record): bool
    {
        $this->recorder->steps[] = 'restoreAccountConfig:'.$this->username();

        return $record->accountConfigItem() !== null;
    }

    public function fixPermissions(): void
    {
        $this->recorder->steps[] = 'fixPermissions:'.$this->username();
    }

    public function repointRunFileCopiedFrom(CopiedFrom $source, ?string $path = null): void
    {
        $this->recorder->copiedFrom = $source;
        $this->recorder->steps[] = 'repointRunFileCopiedFrom:'.$this->username();
    }

    public function adoptEnvVarsCopiedFrom(CopiedFrom $source): void
    {
        $this->recorder->steps[] = 'adoptEnvVarsCopiedFrom:'.$this->username();
    }

    public function adoptAppCredentialsCopiedFrom(CopiedFrom $source): void
    {
        $this->recorder->steps[] = 'adoptAppCredentialsCopiedFrom:'.$this->username();
    }

    public function repointAppFilesCopiedFrom(CopiedFrom $source): void
    {
        $this->recorder->steps[] = 'repointAppFilesCopiedFrom:'.$this->username();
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
        return new class($this, $domainModel, $this->recorder) extends DomainProject
        {
            public function __construct(Project $project, private readonly DomainModel $domain, private readonly KeptRestoreRecordingSystem $recorder)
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
