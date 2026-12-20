<?php

namespace Tests\Integration\System\Project\Backup;

use App\Lib\Limits\ResourceLimit;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Mysql\Users;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A backup restored into a second project: the same restore protocol, aimed at
 * another account, with the databases taking that account's prefix and the
 * project that owns the backup left alone.
 */
class BackupRestoreIntoTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir().'/pa-backup-copy-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/users', 0777, true);

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        $this->app->forgetInstance('encrypter');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->string('domain')->nullable();
            $table->string('email')->nullable();
            $table->string('name')->nullable();
            $table->string('status')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
        });

        // A replacing restore asks which directories the project's other domains are served from.
        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('domain');
            $table->string('type');
            $table->json('details')->nullable();
            $table->timestamps();
        });

        Schema::create('backup_containers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('driver');
            $table->string('location', 1024);
            $table->longText('credentials')->nullable();
            $table->timestamps();
        });

        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('username')->index();
            $table->foreignId('container_id')->constrained('backup_containers')->restrictOnDelete();
            $table->string('kind')->default('manual');
            $table->string('note')->nullable();
            $table->json('contents')->nullable();
            $table->json('async_status')->nullable();
            $table->json('manifest_encryption')->nullable();
            $table->json('restore_details')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('mysql_databases', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('database');
            $table->json('details')->nullable();
            $table->timestamps();
        });

        Schema::create('mysql_users', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('user');
            $table->json('details')->nullable();
            $table->timestamps();
        });

        Schema::create('mysql_sso_users', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('username');
            $table->json('details')->nullable();
            $table->timestamps();
        });

        Schema::create('backup_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_id')->constrained()->cascadeOnDelete();
            $table->string('remote_path', 1024);
            $table->unsignedBigInteger('size_bytes');
            $table->json('details')->nullable();
            $table->timestamps();
            $table->unique(['backup_id', 'remote_path']);
        });
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_a_copy_restores_the_databases_under_the_new_projects_prefix(): void
    {
        $source = $this->makeUser('alice');
        $target = $this->makeUser('bob');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage);
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertEqualsCanonicalizing([
            'extractProjectArchive:project.incoming',
            'swapProject:project.incoming:project.pre-restore',
            'ensureVolume:proj_dbdata',
            'restoreVolume:proj_dbdata',
            'dumpDatabase',
            'restoreDatabase:bob_app',
            'discardVolumeAside:proj_dbdata',
            'discardProjectAside:project.pre-restore',
        ], $copy->calls);
        $this->assertArrayNotHasKey('alice_app', $copy->restoredDumps);
        $this->assertSame('running', $target->fresh()->asyncStatus()['restore'], 'a copy is completed only once it is started');
    }

    public function test_a_copy_loads_the_source_dump_rewritten_for_the_new_project(): void
    {
        $source = $this->makeUser('alice');
        $target = $this->makeUser('bob');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage);
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertStringEndsWith('/database-alice_app.sql.gz', $copy->restoredDumps['bob_app']);
        $this->assertSame(
            ['from' => 'alice_app', 'account' => 'bob_app'],
            $copy->copiedDatabases['bob_app'],
            'the dump is loaded as the new project\'s own application database account',
        );
    }

    public function test_a_copy_leaves_the_backup_it_was_made_from_alone(): void
    {
        $source = $this->makeUser('alice');
        $target = $this->makeUser('bob');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage);
        $before = $backup->fresh()->async_status;

        $copy = $this->copy($source, $target, $backup, $storage, $this->recordingSystem());
        $copy->restoreInto($this->project($target, $this->recordingSystem()));

        $backup->refresh();
        $this->assertNull($backup->restore_details);
        $this->assertSame($before, $backup->async_status);
        $this->assertNull($backup->error);
    }

    public function test_a_copy_stops_and_starts_nothing(): void
    {
        $source = $this->makeUser('alice');
        $target = $this->makeUser('bob');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage);
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertNotContains('composeStop', $copy->calls);
        $this->assertNotContains('composeStart', $copy->calls);
    }

    public function test_a_failed_copy_records_the_failure_on_the_new_project(): void
    {
        $source = $this->makeUser('alice');
        $target = $this->makeUser('bob');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage);
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system, restoreVolumeThrows: true);
        $copy->restoreInto($this->project($target, $system));

        $target->refresh();
        $this->assertSame('failed', $target->asyncStatus()['restore']);
        $this->assertSame('Restore failed: Volume proj_dbdata could not be restored: volume restore failed', $target->getDetails()['error']);
        $this->assertContains('rollbackVolume:proj_dbdata', $copy->calls);
        $this->assertNotContains('discardVolumeAside:proj_dbdata', $copy->calls);
        $this->assertNull($backup->fresh()->restore_details);
        $this->assertNull($backup->fresh()->error);
    }

    /**
     * A PHP hosting copy: each dump loads under the new project's prefix, never into the source's database, and the
     * backup's home is swapped into the new project's home, staged under the new project's own name. Each dump is loaded
     * as the new project's SSO account, which holds every privilege on the database ensureRow() recorded first.
     */
    public function test_a_php_hosting_copy_restores_the_databases_under_the_new_prefix_and_the_home_into_the_new_home(): void
    {
        $source = $this->makeUser('alice', 'default');
        $target = $this->makeUser('bob', 'default');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp', 'alice_shop']);
        $system = $this->recordingSystem();
        foreach (['bob_wp', 'bob_shop'] as $database) {
            DB::table('mysql_databases')->insert(['user_id' => $target->id, 'database' => $database]);
        }

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertContains('restoreDatabase:bob_wp', $copy->calls);
        $this->assertContains('restoreDatabase:bob_shop', $copy->calls);
        $this->assertNotContains('restoreDatabase:alice_wp', $copy->calls);
        $this->assertNotContains('restoreDatabase:alice_shop', $copy->calls);
        $this->assertSame(['from' => 'alice_wp', 'account' => ''], $copy->copiedDatabases['bob_wp']);
        $this->assertContains("swapHome:.restore-{$backup->id}:.pre-restore-{$backup->id}", $copy->calls);
        $this->assertContains("discardHomeAside:.pre-restore-{$backup->id}", $copy->calls);
        $this->assertStringContainsString("/bob/{$backup->id}/", $copy->restoredDumps['bob_wp'], 'a copy stages under its own name');
        $this->assertSame('running', $target->fresh()->asyncStatus()['restore'], 'a copy is completed only once it is served');
        $this->assertNull($backup->fresh()->restore_details);
    }

    /**
     * The backup records the gzip size of its home, far less than the home takes unpacked. Root would unpack it past
     * the new account's quota, after which the account cannot even rewrite wp-config.php; the restore must stop
     * before any file or database is written.
     */
    public function test_a_copy_whose_files_unpack_past_the_new_projects_disk_limit_is_refused_before_anything_is_written(): void
    {
        $source = $this->makeUser('alice', 'default');
        $target = $this->makeUser('bob', 'default', diskLimitMb: 1);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp'], filesContents: str_repeat('a', 3 * 1024 * 1024));
        $files = $backup->items->first(fn ($item) => ($item->details['type'] ?? null) === 'files');
        $this->assertLessThan(1024 * 1024, $files->size_bytes, 'the recorded gzip size fits the limit');
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $target->refresh();
        $this->assertSame('failed', $target->asyncStatus()['restore']);
        $this->assertStringContainsString('disk limit of 1 MB', (string) $target->getDetails()['error']);
        $this->assertSame([], array_values(array_filter(
            $copy->calls,
            static fn (string $call): bool => str_starts_with($call, 'extractHomeArchive')
                || str_starts_with($call, 'swapHome')
                || str_starts_with($call, 'restoreDatabase'),
        )));
    }

    /** A disk limit of 0 is a real zero cap, as on the quota, not "no limit": files that unpack to anything exceed it. */
    public function test_a_copy_into_a_project_whose_disk_limit_is_zero_is_refused_before_anything_is_written(): void
    {
        $source = $this->makeUser('alice', 'default');
        $target = $this->makeUser('bob', 'default', diskLimitMb: 0);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp'], filesContents: str_repeat('a', 64 * 1024));
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $target->refresh();
        $this->assertSame('failed', $target->asyncStatus()['restore']);
        $this->assertStringContainsString('disk limit of 0 MB', (string) $target->getDetails()['error']);
        $this->assertNotContains("swapHome:.restore-{$backup->id}:.pre-restore-{$backup->id}", $copy->calls);
    }

    public function test_a_copy_whose_files_unpack_within_the_new_projects_disk_limit_is_restored(): void
    {
        $source = $this->makeUser('alice', 'default');
        $target = $this->makeUser('bob', 'default', diskLimitMb: 4);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp'], filesContents: str_repeat('a', 3 * 1024 * 1024));
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertSame('running', $target->fresh()->asyncStatus()['restore']);
        $this->assertContains("swapHome:.restore-{$backup->id}:.pre-restore-{$backup->id}", $copy->calls);
    }

    /**
     * Root unpacks past the account's inode quota as it does past its disk quota: a copy of a 3000-file home into a
     * project with a 100-inode limit completed, and the new account could not create a single file.
     */
    public function test_a_copy_whose_files_unpack_past_the_new_projects_inode_limit_is_refused_before_anything_is_written(): void
    {
        $source = $this->makeUser('alice', 'default');
        $target = $this->makeUser('bob', 'default', inodesLimit: 100);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp'], filesContents: $this->tarOf(150));
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $target->refresh();
        $this->assertSame('failed', $target->asyncStatus()['restore']);
        $this->assertStringContainsString("the new project's inode limit of 100", (string) $target->getDetails()['error']);
        $this->assertSame([], array_values(array_filter(
            $copy->calls,
            static fn (string $call): bool => str_starts_with($call, 'extractHomeArchive')
                || str_starts_with($call, 'swapHome')
                || str_starts_with($call, 'restoreDatabase'),
        )));
    }

    public function test_a_copy_whose_files_fit_the_new_projects_inode_limit_is_restored(): void
    {
        $source = $this->makeUser('alice', 'default');
        $target = $this->makeUser('bob', 'default', inodesLimit: 500);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp'], filesContents: $this->tarOf(150));
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertSame('running', $target->fresh()->asyncStatus()['restore']);
        $this->assertContains("swapHome:.restore-{$backup->id}:.pre-restore-{$backup->id}", $copy->calls);
    }

    /** A volume lands in the inner Docker store under its own uids, which the account's inode quota never counts. */
    public function test_a_copy_whose_volume_holds_more_entries_than_the_new_projects_inode_limit_is_restored(): void
    {
        $source = $this->makeUser('alice');
        $target = $this->makeUser('bob', inodesLimit: 100);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($source, $storage, ['alice_wp'], filesContents: $this->tarOf(10), volumeContents: $this->tarOf(150));
        $system = $this->recordingSystem();

        $copy = $this->copy($source, $target, $backup, $storage, $system);
        $copy->restoreInto($this->project($target, $system));

        $this->assertNotSame('failed', $target->fresh()->asyncStatus()['restore'], (string) ($target->fresh()->getDetails()['error'] ?? ''));
        $this->assertContains('restoreVolume:proj_dbdata', $copy->calls);
    }

    /** The same in place: the backup holds 150 entries, the inode limit was lowered to 50 since. */
    public function test_an_in_place_restore_that_replaces_the_files_is_refused_past_the_projects_inode_limit(): void
    {
        $user = $this->makeUser('alice', 'default');
        $storage = new FakeStorage();
        $backup = $this->completedBackup($user, $storage, ['alice_wp'], filesContents: $this->tarOf(148));
        $user->setLimit(ResourceLimit::byKey('inodes_limit'), 50);
        $user->save();
        $system = $this->recordingSystem();

        $restore = new BackupDouble($this->project($user->fresh(), $system), $backup, $storage);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertStringContainsString("the project's inode limit of 50", (string) $backup->error);
        $this->assertSame([], array_values(array_filter(
            $restore->calls,
            static fn (string $call): bool => str_starts_with($call, 'extractHomeArchive')
                || str_starts_with($call, 'swapHome')
                || str_starts_with($call, 'restoreDatabase'),
        )));
    }

    /** A restore that keeps the files there now is unpacked by the account, whose own quota stops it. */
    public function test_an_in_place_restore_that_keeps_the_files_is_left_to_the_accounts_quota(): void
    {
        $user = $this->makeUser('alice', 'default', inodesLimit: 50);
        $storage = new FakeStorage();
        $backup = $this->completedBackup($user, $storage, ['alice_wp'], filesContents: $this->tarOf(148));
        $system = $this->recordingSystem();

        $restore = new BackupDouble($this->project($user, $system), $backup, $storage);
        $restore->restore([], [], false);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains("mergeIntoHome:.restore-{$backup->id}", $restore->calls);
    }

    /** An uncompressed tar of a home with a public_html of $files files: $files + 2 entries with . and the folder. */
    private function tarOf(int $files): string
    {
        $dir = $this->tmpRoot.'/home-'.bin2hex(random_bytes(4));
        mkdir($dir.'/public_html', 0777, true);
        for ($i = 0; $i < $files; $i++) {
            file_put_contents("{$dir}/public_html/f{$i}.txt", (string) $i);
        }

        return (new Process(['tar', '-cf', '-', '-C', $dir, '.']))->mustRun()->getOutput();
    }

    private function copy(
        User $source,
        User $target,
        BackupRecord $backup,
        FakeStorage $storage,
        System $system,
        bool $restoreVolumeThrows = false,
    ): BackupDouble {
        return new BackupDouble(
            $this->project($source, $system),
            $backup,
            $storage,
            restoreVolumeThrows: $restoreVolumeThrows,
        );
    }

    /** @param list<string> $databases */
    private function completedBackup(User $source, FakeStorage $storage, array $databases = ['alice_app'], ?string $filesContents = null, ?string $volumeContents = null): BackupRecord
    {
        $record = BackupRecord::prepare($source, $this->makeContainer(), 'artisan');
        $backup = new BackupDouble($this->project($source, $this->recordingSystem()), $record, $storage, databases: $databases);
        $backup->filesContents = $filesContents;
        $backup->volumeContents = $volumeContents;
        $backup->run();

        return $record->fresh(['items']);
    }

    private function project(User $user, System $system): Project
    {
        return new Project($system, $user);
    }

    private function recordingSystem(): CopyRecordingSystem
    {
        return new CopyRecordingSystem($this->tmpRoot);
    }

    /** A PHP hosting account is made without a Linux user, so handing its home over runs nothing here. */
    private function makeUser(string $username, string $template = 'dind', ?int $diskLimitMb = null, ?int $inodesLimit = null): User
    {
        $user = new User();
        $user->username = $username;
        $user->domain = $username.'.example.test';
        $user->email = $username.'@example.test';
        $user->name = $username;
        $user->status = 'active';
        $user->details = ['template' => $template, 'mysql_prefix' => $username.'_']
            + ($template === 'dind' ? ['UID' => 1000, 'GID' => 1000] : [])
            + ($diskLimitMb !== null ? ['disk_space_limit' => $diskLimitMb] : [])
            + ($inodesLimit !== null ? ['inodes_limit' => $inodesLimit] : []);
        $user->save();

        return $user;
    }

    private function makeContainer(): BackupContainer
    {
        $container = new BackupContainer();
        $container->name = 'test-'.uniqid('', true);
        $container->driver = 'local';
        $container->location = '/tmp/backups';
        $container->credentials = null;
        $container->save();

        return $container;
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}

/** Records the commands a restore runs, host and engine alike. */
class CopyRecordingSystem extends System
{
    /** @var list<list<string>> */
    public array $commands = [];

    public CopyRecordingMysql $mysql;

    public function __construct(private string $engineRoot)
    {
        $this->mysql = new CopyRecordingMysql;
    }

    public function mysql(): Mysql
    {
        return $this->mysql;
    }

    public function engineDirPath(): string
    {
        return $this->engineRoot;
    }

    public function filesystem(): Filesystem
    {
        return new class ($this) extends Filesystem {
            public function assertFreeSpace(int $bytes): void {}
        };
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $this->commands[] = is_array($cmd) ? array_values($cmd) : [$cmd];

        return '';
    }

    public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $this->commands[] = is_array($cmd) ? array_values($cmd) : [$cmd];

        return '';
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $this->commands[] = is_array($cmd) ? array_values($cmd) : [$cmd];

        $process = new Process(['sh', '-c', 'exit 1']);
        $process->run();

        return $process;
    }
}

/** The accounts and grants a copy's import account is given; sites-db has none of them yet. */
class CopyRecordingMysql extends Mysql
{
    /** @var list<string> */
    public array $users = [];

    /** @var list<array{0: string, 1: string, 2: string}> */
    public array $granted = [];

    public function __construct()
    {
        parent::__construct(null);
    }

    public function users(): Users
    {
        return new class ($this) extends Users {
            public function __construct(private CopyRecordingMysql $server)
            {
                parent::__construct(new PDO('sqlite::memory:'), '%');
            }

            public function userExists(string $name): bool
            {
                return in_array($name, $this->server->users, true);
            }

            public function createUser(string $name, string $password): void
            {
                $this->server->users[] = $name;
            }
        };
    }

    public function privileges(): Privileges
    {
        return new class ($this) extends Privileges {
            public function __construct(private CopyRecordingMysql $server)
            {
                parent::__construct(new PDO('sqlite::memory:'), '%');
            }

            public function showPrivileges(string $user): array
            {
                return [];
            }

            public function revokeAll(string $user): void
            {
                $this->server->granted = array_values(array_filter(
                    $this->server->granted,
                    static fn (array $grant): bool => $grant[0] !== $user,
                ));
            }

            public function updatePrivileges(string $user, string $database, string $privileges): void
            {
                $this->server->granted[] = [$user, $database, $privileges];
            }
        };
    }
}
