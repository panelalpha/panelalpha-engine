<?php

namespace Tests\Integration\System\Project\Backup;

use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\Domain;
use App\Models\User;
use App\Support\JobBudget;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use App\System\Services\Webserver;
use Symfony\Component\Process\Process;
use Tests\Support\HostCommand;
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/pa-sys-backup-restore-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/users/alice', 0777, true);

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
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

        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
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

    public function test_classic_restore_swaps_the_home_and_restores_databases(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('completed', $backup->restoreStatus());
        $this->assertNull($backup->error);
        $this->assertTrue($this->hostCallsContain($restore->calls, 'extractHomeArchive:'));
        $this->assertContains('swapHome:.restore-' . $backup->id . ':.pre-restore-' . $backup->id, $restore->calls);
        $this->assertContains('discardHomeAside:.pre-restore-' . $backup->id, $restore->calls);
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertNotContains('composeStop', $restore->calls);
    }

    public function test_a_replacing_restore_keeps_the_directories_of_the_projects_other_domains(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        foreach ([['alice.example.test', 'main', '/public_html'], ['addon.test', 'addon', '/addon.test/public_html'], ['blog.alice.example.test', 'sub', '/blog.alice.example.test/public_html']] as [$name, $type, $root]) {
            Domain::make(['user_id' => $user->id, 'domain' => $name, 'type' => $type, 'details' => ['document_root' => $root]])->save();
        }
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertSame(['addon.test', 'blog.alice.example.test', '.panelalpha-cookie-isolation.php', 'public_html'], $restore->keptHomeEntries);
    }

    /** @return iterable<string, array{string, string}> */
    public static function mainSitesTheBackupMayNotHold(): iterable
    {
        yield 'a main domain switched to an addon' => ['new-main.test', '/new-main.test/public_html'];
        yield 'a document root moved' => ['alice.example.test', '/customdoc/public_html'];
    }

    #[DataProvider('mainSitesTheBackupMayNotHold')]
    public function test_a_replacing_restore_keeps_the_directory_of_the_current_main_site(string $main, string $root): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);
        Domain::make(['user_id' => $user->id, 'domain' => $main, 'type' => 'main', 'details' => ['document_root' => $root]])->save();

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains(explode('/', $root)[1], $restore->keptHomeEntries);
    }

    public function test_a_filter_naming_a_database_the_backup_does_not_hold_restores_nothing(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore([], ['databases' => ['alice_ap']]);

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertStringContainsString('exclude.databases names a database the backup does not hold: alice_ap', (string) $backup->error);
        $this->assertNotContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertFalse($this->hostCallsContain($restore->calls, 'extractHomeArchive:'));
    }

    public function test_classic_restore_without_deleting_existing_files_merges_through_a_scratch_directory(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore([], [], false);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $incoming = '.restore-' . $backup->id;
        $this->assertSame(
            ['removeHomeEntry:' . $incoming, 'mergeIntoHome:' . $incoming, 'removeHomeEntry:' . $incoming],
            $this->homeFileCalls($restore->calls),
        );
    }

    #[DataProvider('classicRestores')]
    public function test_a_classic_restore_has_the_vhosts_follow_the_restored_php_settings(bool $deleteExistingFiles): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $user->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $user->save();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $this->makeContainer(), $storage);
        $backup = $created->model()->fresh(['items']);
        $system = $this->systemWithFreeSpace();
        $system->homes = $this->tmpRoot . '/homes';
        mkdir($system->homes . '/alice', 0777, true);
        $system->webserver = $this->createMock(Webserver::class);
        $prepends = [];
        $system->webserver->expects($this->atLeastOnce())->method('keepCookieIsolationPrepend')->with($user)
            ->willReturnCallback(static function () use (&$prepends): void {
                $prepends[] = 'written';
            });
        $system->webserver->expects($this->once())->method('followOpenBasedir')->with($user)
            ->willReturnCallback(static function () use (&$prepends): void {
                $prepends[] = 'followed';
            });

        (new BackupDouble(new Project($system, $user), $backup, $storage))->restore([], [], $deleteExistingFiles);

        $this->assertSame('completed', $backup->fresh()->restoreStatus(), (string) $backup->fresh()->error);
        $this->assertSame(['written', 'followed'], array_slice($prepends, -2));
    }

    /** @return iterable<string, array{bool}> */
    public static function classicRestores(): iterable
    {
        yield 'replacing the files' => [true];
        yield 'over the files there now' => [false];
    }

    public function test_a_failed_merge_still_removes_the_scratch_directory(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, mergeIntoHomeThrows: true);
        $restore->restore([], [], false);

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertStringContainsString('home merge failed', (string) $backup->error);
        $incoming = '.restore-' . $backup->id;
        $this->assertSame(
            ['removeHomeEntry:' . $incoming, 'mergeIntoHome:' . $incoming, 'removeHomeEntry:' . $incoming],
            $this->homeFileCalls($restore->calls),
        );
    }

    public function test_classic_restore_rolls_the_home_back_when_the_swap_fails(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, swapHomeThrows: true);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertStringContainsString('home swap failed', (string) $backup->error);
        $this->assertContains('rollbackHome:.restore-' . $backup->id . ':.pre-restore-' . $backup->id, $restore->calls);
        $this->assertNotContains('discardHomeAside:.pre-restore-' . $backup->id, $restore->calls);
    }

    public function test_classic_restore_of_only_databases_leaves_files_alone(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore(['files' => false, 'volumes' => [], 'databases' => ['alice_app']]);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertFalse($this->hostCallsContain($restore->calls, 'extractHomeArchive:'));
        $this->assertFalse($this->hostCallsContain($restore->calls, 'mergeIntoHome:'));
    }

    public function test_classic_restore_dumps_each_database_before_importing_it(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $dumpIndex = array_search('dumpDatabase', $restore->calls, true);
        $importIndex = array_search('restoreDatabase:alice_app', $restore->calls, true);
        $this->assertNotFalse($dumpIndex);
        $this->assertNotFalse($importIndex);
        $this->assertLessThan($importIndex, $dumpIndex);
    }

    public function test_a_failed_classic_database_import_puts_the_database_back_and_keeps_the_home(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, restoreDatabaseThrows: true);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertSame('Restore failed: database restore failed', $backup->error);
        $this->assertSame(2, $this->countCalls($restore->calls, 'restoreDatabase:alice_app'), 'the import, then the pre-restore dump');
        $this->assertNotContains('swapHome:.restore-' . $backup->id . ':.pre-restore-' . $backup->id, $restore->calls);
        $this->assertNotContains('discardHomeAside:.pre-restore-' . $backup->id, $restore->calls);
    }

    public function test_a_failed_classic_home_swap_puts_the_restored_databases_back(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, swapHomeThrows: true);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertSame('Restore failed: home swap failed', $backup->error);
        $this->assertContains('rollbackHome:.restore-' . $backup->id . ':.pre-restore-' . $backup->id, $restore->calls);
        $this->assertSame(2, $this->countCalls($restore->calls, 'restoreDatabase:alice_app'), 'the import, then the pre-restore dump');
    }

    public function test_a_postgresql_database_is_restored_by_its_own_server_and_filtered_by_its_own_key(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        (new BackupDouble($this->project($user), $record, $storage, pgsqlDatabases: ['alice_app']))->run();
        $backup = $record->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, pgsqlDatabases: ['alice_app']);
        $restore->restore(['files' => false, 'volumes' => [], 'databases' => [], 'pgsql_databases' => ['alice_app']]);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains('restorePgsqlDatabase:alice_app', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_app', $restore->calls);
    }

    public function test_a_container_restore_puts_both_kinds_of_database_back(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        (new BackupDouble($this->project($user), $record, $storage, pgsqlDatabases: ['alice_app']))->run();
        $backup = $record->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, pgsqlDatabases: ['alice_app']);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains('dumpPgsqlDatabase:alice_app', $restore->calls);
        $this->assertContains('restorePgsqlDatabase:alice_app', $restore->calls);
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
    }

    public function test_incomplete_backup_cannot_restore(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();

        $backup = new BackupRecord();
        $backup->user_id = $user->id;
        $backup->username = $user->username;
        $backup->container_id = $container->id;
        $backup->async_status = ['backup' => 'pending'];
        $backup->save();

        $double = new BackupDouble($this->project($user), $backup, $storage);

        try {
            $double->restore();
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Backup is not complete', $e->getMessage());
        }

        $this->assertNotContains('composeStop', $double->calls);
    }

    public function test_a_restore_tells_each_step_for_the_task_log(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $container, $storage)->model()->fresh(['items']);
        $steps = [];

        (new BackupDouble($this->project($user), $backup, $storage))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            })
            ->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertMatchesRegularExpression("/^Restoring backup {$backup->id}: 3 item\\(s\\), [0-9.]+ (B|KB) \\(alice_app, files, dbdata\\)$/", $steps[0]);
        $this->assertSame('Stopping the app while it is restored', $steps[1]);
        // The account's own state (~/.panelalpha) comes down with the three items chosen.
        $this->assertMatchesRegularExpression('/^Downloading 5 item\\(s\\), [0-9.]+ (B|KB), and checking each checksum$/', $steps[2]);
        $this->assertSame([
            'Downloaded; every checksum matches',
            'Putting the project files back',
            'Restoring the database alice_app',
            'Restoring the volume dbdata',
            'The app is started again',
        ], array_slice($steps, 3));
    }

    /** An app stopped on request stays stopped through a restore, so the log does not say it is started. */
    public function test_a_restore_of_an_app_that_was_not_running_does_not_say_it_is_started_again(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $container, $storage)->model()->fresh(['items']);
        $steps = [];
        $restore = (new BackupDouble($this->project($user), $backup, $storage))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            });
        $restore->appWasNotRunning = true;

        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertNotContains('The app is started again', $steps);
        $this->assertSame('The app was not running, so it stays stopped', $steps[array_key_last($steps)]);
    }

    public function test_a_restore_that_fails_a_checksum_says_how_far_it_got(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $container, $storage)->model()->fresh(['items']);
        foreach ($backup->items as $item) {
            $storage->readStreamOverrides[$item->remote_path] = 'tampered-content';
        }
        $steps = [];

        (new BackupDouble($this->project($user), $backup, $storage))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            })
            ->restore();

        $this->assertSame('failed', $backup->fresh()->restoreStatus());
        $this->assertStringStartsWith('Downloading ', (string) end($steps), 'the last step is the one that failed');
        $this->assertNotContains('Downloaded; every checksum matches', $steps);
    }

    public function test_sha256_mismatch_aborts_before_host_restore(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $double = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $double->model()->fresh(['items']);

        foreach ($backup->items as $item) {
            $storage->readStreamOverrides[$item->remote_path] = 'tampered-content';
        }

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertStringContainsString('Checksum mismatch', (string) $backup->error);
        $this->assertNotContains('swapProject:project.incoming:project.pre-restore', $restore->calls);
        $this->assertNotContains('extractProjectArchive:project.incoming', $restore->calls);
        $this->assertFalse($this->hostCallsContain($restore->calls, 'restoreVolume'));
        $this->assertContains('composeStop', $restore->calls);
        $this->assertContains('composeStart', $restore->calls);
    }

    public function test_happy_path_restores_all_components(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $backup->refresh();
        $this->assertSame('completed', $backup->restoreStatus());
        $this->assertNull($backup->error);
        $this->assertContains('extractProjectArchive:project.incoming', $restore->calls);
        $this->assertContains('swapProject:project.incoming:project.pre-restore', $restore->calls);
        $this->assertContains('ensureVolume:proj_dbdata', $restore->calls);
        $this->assertContains('restoreVolume:proj_dbdata', $restore->calls);
        $this->assertContains('dumpDatabase', $restore->calls);
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertContains('discardProjectAside:project.pre-restore', $restore->calls);
        $this->assertContains('composeStart', $restore->calls);

        $extractIndex = array_search('extractProjectArchive:project.incoming', $restore->calls, true);
        $swapIndex = array_search('swapProject:project.incoming:project.pre-restore', $restore->calls, true);
        $volumeIndex = array_search('restoreVolume:proj_dbdata', $restore->calls, true);
        $startIndex = array_search('composeStart', $restore->calls, true);
        $this->assertNotFalse($extractIndex);
        $this->assertNotFalse($swapIndex);
        $this->assertNotFalse($volumeIndex);
        $this->assertNotFalse($startIndex);
        $this->assertLessThan($swapIndex, $extractIndex);
        $this->assertLessThan($volumeIndex, $swapIndex);
        $this->assertLessThan($startIndex, $volumeIndex);
    }

    public function test_a_container_restore_puts_the_account_config_back_with_the_files(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);
        $storage->calls = [];

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertSame([
            'readStream:alice/1/database-alice_app.sql.gz',
            'readStream:alice/1/files.tar.gz',
            'readStream:alice/1/manifest.json',
            'readStream:alice/1/panelalpha.tar.gz',
            'readStream:alice/1/volume-dbdata.tar.gz',
        ], $this->read($storage));
        $swap = array_search('swapProject:project.incoming:project.pre-restore', $restore->calls, true);
        $config = array_search('restoreAccountConfigInPlace:panelalpha.tar.gz', $restore->calls, true);
        $volume = array_search('restoreVolume:proj_dbdata', $restore->calls, true);
        $discard = array_search('discardAccountConfigAside', $restore->calls, true);
        $start = array_search('composeStart', $restore->calls, true);
        $this->assertNotFalse($config);
        $this->assertNotFalse($discard);
        $this->assertLessThan($config, $swap, 'the files come back first');
        $this->assertLessThan($volume, $config, 'and the directory before anything that can still fail');
        $this->assertLessThan($discard, $volume, 'the directory replaced is kept until every component is back');
        $this->assertLessThan($start, $discard);
        $this->assertNotContains('rollbackAccountConfig', $restore->calls);
    }

    public function test_only_the_files_bring_the_account_config_with_them(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore(['files' => true]);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains('restoreAccountConfigInPlace:panelalpha.tar.gz', $restore->calls);
        $this->assertNotContains('restoreVolume:proj_dbdata', $restore->calls);
    }

    /**
     * @param array<string, mixed> $only
     * @param array<string, mixed> $exclude
     */
    #[DataProvider('selectionsWithoutTheFiles')]
    public function test_a_restore_that_leaves_the_files_out_leaves_the_account_config_as_it_is(array $only, array $exclude): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);
        $storage->calls = [];

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore($only, $exclude);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertNotContains('readStream:alice/1/panelalpha.tar.gz', $storage->calls);
        $this->assertNotContains('readStream:alice/1/manifest.json', $storage->calls);
        $this->assertNotContains('restoreAccountConfigInPlace:panelalpha.tar.gz', $restore->calls);
        $this->assertNotContains('discardAccountConfigAside', $restore->calls);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function selectionsWithoutTheFiles(): array
    {
        return [
            'only a volume' => [['volumes' => ['dbdata']], []],
            'only a database' => [['databases' => ['alice_app']], []],
            'all but the files' => [[], ['files' => true]],
        ];
    }

    public function test_all_but_a_volume_still_brings_the_account_config(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore([], ['volumes' => ['dbdata']]);

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertContains('restoreAccountConfigInPlace:panelalpha.tar.gz', $restore->calls);
        $this->assertNotContains('restoreVolume:proj_dbdata', $restore->calls);
    }

    public function test_a_backup_without_the_account_config_leaves_the_directory_as_it_is(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage, hasAccountConfig: false)->model()->fresh(['items']);
        $storage->calls = [];

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertNotContains('readStream:alice/1/panelalpha.tar.gz', $storage->calls);
        $this->assertSame([], array_values(array_filter($restore->calls, static fn (string $call): bool => str_contains($call, 'AccountConfig'))));
        $this->assertContains('swapProject:project.incoming:project.pre-restore', $restore->calls);
    }

    public function test_a_component_that_fails_puts_the_account_config_back_before_the_files(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, restoreVolumeThrows: true);
        $restore->restore();

        $this->assertSame('failed', $backup->fresh()->restoreStatus());
        $config = array_search('rollbackAccountConfig', $restore->calls, true);
        $files = array_search('rollbackProject:project.pre-restore', $restore->calls, true);
        $this->assertNotFalse($config);
        $this->assertNotFalse($files);
        $this->assertLessThan($files, $config);
        $this->assertSame(1, $this->countCalls($restore->calls, 'rollbackAccountConfig'));
        $this->assertNotContains('discardAccountConfigAside', $restore->calls);
        $this->assertContains('composeStart', $restore->calls);
    }

    public function test_an_account_config_that_cannot_be_put_back_fails_the_restore_before_any_component(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restoreAccountConfigThrows = true;
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertSame('Restore failed: account config restore failed', $backup->error);
        $this->assertContains('rollbackAccountConfig', $restore->calls);
        $this->assertContains('rollbackProject:project.pre-restore', $restore->calls);
        $this->assertNotContains('restoreVolume:proj_dbdata', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertNotContains('discardProjectAside:project.pre-restore', $restore->calls);
        $this->assertContains('composeStart', $restore->calls);
    }

    public function test_a_php_hosting_restore_reads_neither_the_manifest_nor_an_account_config(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $storage = new FakeStorage();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage)->model()->fresh(['items']);
        $storage->calls = [];

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertSame(['readStream:alice/1/database-alice_app.sql.gz', 'readStream:alice/1/home.tar.gz'], $this->read($storage));
        $this->assertSame([], array_values(array_filter($restore->calls, static fn (string $call): bool => str_contains($call, 'AccountConfig'))));
    }

    /** @return list<string> what the restore read from the store, sorted */
    private function read(FakeStorage $storage): array
    {
        $read = array_values(array_filter($storage->calls, static fn (string $call): bool => str_starts_with($call, 'readStream:')));
        sort($read);

        return $read;
    }

    /** A restore holds the deploy lock too; the lock names it so a refusal can say which. */
    public function test_a_restore_records_itself_as_the_lock_holder(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $holderDuringRestore = null;
        $restore = new BackupDouble(
            $this->project($user),
            $backup,
            $storage,
            onComposeStop: function () use (&$holderDuringRestore): void {
                $holderDuringRestore = DeployLock::heldBy('alice');
            },
        );
        $restore->restore();

        $this->assertSame(DeployLock::HOLDER_RESTORE, $holderDuringRestore);
        $this->assertNull(DeployLock::heldBy('alice'), 'the lock is released when the restore ends');
    }

    public function test_swap_failure_with_successful_rollback_starts_compose(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble(
            $this->project($user),
            $backup,
            $storage,
            swapProjectThrows: true,
        );
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertContains('rollbackProject:project.pre-restore', $restore->calls);
        $this->assertContains('composeStart', $restore->calls);
    }

    public function test_swap_failure_with_failed_rollback_leaves_stack_stopped(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble(
            $this->project($user),
            $backup,
            $storage,
            swapProjectThrows: true,
            rollbackProjectThrows: true,
        );
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertStringContainsString('project.pre-restore', (string) $backup->error);
        $this->assertContains('composeStop', $restore->calls);
        $this->assertNotContains('composeStart', $restore->calls);
    }

    public function test_cannot_combine_include_and_exclude(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage);
        try {
            $restore->restore(['files' => true], ['files' => true]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cannot combine include and exclude', $e->getMessage());
        }

        $this->assertNotContains('composeStop', $restore->calls);
    }

    public function test_volume_restore_failure_rolls_back_project_and_volume(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble(
            $this->project($user),
            $backup,
            $storage,
            restoreVolumeThrows: true,
        );
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertContains('rollbackVolume:proj_dbdata', $restore->calls);
        $this->assertContains('rollbackProject:project.pre-restore', $restore->calls);
        $this->assertContains('composeStart', $restore->calls);
    }

    /** Each volume keeps what it replaced aside until every item is back, so a later failure can put it back. */
    public function test_the_second_of_two_volumes_failing_puts_the_first_back_and_starts_the_stack_again(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $volumes = self::twoVolumes();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage, volumes: $volumes)->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, volumes: $volumes);
        $restore->failingVolume = 'proj_uploads';
        $restore->restore();

        $backup->refresh();
        $this->assertSame('failed', $backup->restoreStatus());
        $this->assertSame('Restore failed: Volume proj_uploads could not be restored: volume restore failed', $backup->error);
        $this->assertSame(
            ['restoreVolume:proj_dbdata', 'restoreVolume:proj_uploads', 'rollbackVolume:proj_uploads', 'rollbackVolume:proj_dbdata'],
            $this->volumeCalls($restore->calls),
        );
        $this->assertContains('rollbackProject:project.pre-restore', $restore->calls);
        $this->assertSame('composeStart', end($restore->calls));
    }

    public function test_a_restore_that_went_through_discards_what_each_volume_set_aside_before_the_stack_starts(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $volumes = self::twoVolumes();
        $backup = $this->makeCompletedBackup($user, $this->makeContainer(), $storage, volumes: $volumes)->model()->fresh(['items']);

        $restore = new BackupDouble($this->project($user), $backup, $storage, volumes: $volumes);
        $restore->restore();

        $this->assertSame('completed', $backup->fresh()->restoreStatus());
        $this->assertSame(
            ['restoreVolume:proj_dbdata', 'restoreVolume:proj_uploads', 'discardVolumeAside:proj_dbdata', 'discardVolumeAside:proj_uploads'],
            $this->volumeCalls($restore->calls),
        );
        $this->assertLessThan(
            array_search('discardVolumeAside:proj_dbdata', $restore->calls, true),
            array_search('restoreDatabase:alice_app', $restore->calls, true),
        );
        $this->assertSame('composeStart', end($restore->calls));
    }

    public function test_a_database_restore_failure_rolls_back_on_the_cleanup_reserve(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $created = $this->makeCompletedBackup($user, $container, $storage);
        $backup = $created->model()->fresh(['items']);

        $restore = new BackupDouble(
            $this->project($user),
            $backup,
            $storage,
            restoreDatabaseThrows: true,
        );
        $restore->restore();

        $this->assertSame('failed', $backup->fresh()->restoreStatus());
        $this->assertSame([null, JobBudget::CLEANUP_SECONDS], $restore->databaseRestoreTimeouts);
    }

    /**
     * @param list<string> $calls
     * @return list<string>
     */
    private function homeFileCalls(array $calls): array
    {
        return array_values(array_filter(
            $calls,
            static fn (string $call): bool => preg_match('/^(removeHomeEntry|mergeIntoHome|extractHomeArchive|swapHome):/', $call) === 1,
        ));
    }

    /** @return list<array{name: string, docker_name: string}> */
    private static function twoVolumes(): array
    {
        return [['name' => 'dbdata', 'docker_name' => 'proj_dbdata'], ['name' => 'uploads', 'docker_name' => 'proj_uploads']];
    }

    /**
     * @param list<string> $calls
     * @return list<string>
     */
    private function volumeCalls(array $calls): array
    {
        return array_values(array_filter($calls, static fn (string $call): bool => preg_match('/^(restore|rollback|discard)Volume/', $call) === 1));
    }

    /**
     * @param list<string> $calls
     */
    private function countCalls(array $calls, string $call): int
    {
        return count(array_keys($calls, $call, true));
    }

    /**
     * @param list<string> $calls
     */
    private function hostCallsContain(array $calls, string $needle): bool
    {
        foreach ($calls as $call) {
            if (str_starts_with($call, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<array{name: string, docker_name: string}>  $volumes */
    private function makeCompletedBackup(
        User $user,
        BackupContainer $container,
        FakeStorage $storage,
        bool $hasAccountConfig = true,
        array $volumes = [['name' => 'dbdata', 'docker_name' => 'proj_dbdata']],
    ): BackupDouble {
        $project = $this->project($user);
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble($project, $record, $storage, volumes: $volumes, hasAccountConfig: $hasAccountConfig);

        try {
            $backup->run();
        } catch (\Throwable) {
            $record->refresh();
        }

        return $backup;
    }

    private function project(User $user): Project
    {
        return new Project($this->systemWithFreeSpace(), $user);
    }

    private function systemWithFreeSpace(): System
    {
        $engineRoot = $this->tmpRoot;

        return new class ($engineRoot) extends System {
            public ?Webserver $webserver = null;

            public string $homes = '/home';

            public function homesDirPath(): string
            {
                return $this->homes;
            }

            public function __construct(private string $engineRoot)
            {
            }

            public function webserver(): Webserver
            {
                return $this->webserver ?? parent::webserver();
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function filesystem(): Filesystem
            {
                return new class ($this) extends Filesystem {
                    public function assertFreeSpace(int $bytes): void
                    {
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return new class () extends Process {
                    public function __construct()
                    {
                        parent::__construct(['php', '-r', '']);
                    }

                    public function isSuccessful(): bool
                    {
                        return true;
                    }

                    public function getExitCode(): ?int
                    {
                        return 0;
                    }

                    public function getOutput(): string
                    {
                        return '';
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }
                };
            }
        };
    }

    private function makeUser(string $username, ?string $template = 'dind'): User
    {
        $user = new User();
        $user->username = $username;
        $user->domain = $username . '.example.test';
        $user->email = $username . '@example.test';
        $user->name = $username;
        $user->status = 'active';
        $user->details = $template !== null ? ['template' => $template] : [];
        $user->save();

        return $user;
    }

    private function makeContainer(array $credentials = []): BackupContainer
    {
        $container = new BackupContainer();
        $container->name = 'test-' . uniqid('', true);
        $container->driver = 'local';
        $container->location = '/tmp/backups';
        $container->credentials = $credentials !== [] ? $credentials : null;
        $container->save();

        return $container;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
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
