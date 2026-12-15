<?php

namespace Tests\Integration\System\Project\Backup;

use App\Exceptions\DeployAlreadyRunningException;
use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\FailedBackupCleanup;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\User;
use App\Support\JobDeadline;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\Backup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Support\HostCommand;
use Tests\TestCase;

class BackupCreateTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/pa-sys-backup-' . bin2hex(random_bytes(4));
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

    public function test_project_backup_factory_returns_backup(): void
    {
        $user = $this->makeUser('alice');
        $project = $this->project($user);
        $container = $this->makeContainer();
        $record = BackupRecord::prepare($user, $container, 'artisan');

        $backup = $project->backup($record);

        $this->assertInstanceOf(Backup::class, $backup);
        $this->assertSame($record->id, $backup->model()->id);
    }

    public function test_user_id_mismatch_is_not_found(): void
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');
        $container = $this->makeContainer();
        $record = BackupRecord::prepare($bob, $container, 'artisan');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Backup not found');

        $this->project($alice)->backup($record);
    }

    public function test_classic_project_backs_up_the_home_and_every_database(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $backup = $this->createBackup($user, $container, $storage);

        $record = $backup->model()->fresh(['items']);

        $this->assertSame('completed', $record->backupStatus());
        $this->assertNull($record->error);
        $this->assertSame('manual', $record->kind);
        $this->assertSame(['files' => true, 'databases' => true], $record->contents);
        $this->assertContains('tarHome', $backup->calls);
        $this->assertNotContains('composeStop', $backup->calls);
        $this->assertNotContains('tarVolume', $backup->calls);

        $paths = $record->items()->orderBy('remote_path')->pluck('remote_path')->all();
        $this->assertSame([
            'alice/1/database-alice_app.sql.gz',
            'alice/1/home.tar.gz',
            'alice/1/manifest.json',
        ], $paths);
        $this->assertNotContains('tarAccountConfig', $backup->calls, 'the home archive holds ~/.panelalpha');

        $filesItem = $record->items->first(
            static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === 'files',
        );
        $this->assertNotNull($filesItem);
        $this->assertSame('home', $filesItem->details['scope']);
    }

    public function test_happy_path_creates_backup_with_items(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $backup = $this->createBackup($user, $container, $storage);

        $stopIndex = array_search('composeStop', $backup->calls, true);
        $startIndex = array_search('composeStart', $backup->calls, true);

        $this->assertNotFalse($stopIndex);
        $this->assertNotFalse($startIndex);
        $this->assertLessThan($startIndex, $stopIndex);
        $this->assertSame('composeStart', $backup->calls[array_key_last($backup->calls)]);
        $this->assertSame(['put', 'put', 'put', 'put', 'put'], $storage->calls);
        $this->assertContains('tarProject', $backup->calls);
        $this->assertContains('tarAccountConfig', $backup->calls);
        $this->assertContains('tarVolume', $backup->calls);
        $this->assertContains('dumpDatabase', $backup->calls);

        $record = $backup->model()->fresh(['items']);
        $this->assertSame('completed', $record->backupStatus());
        $this->assertNull($record->error);
        $this->assertSame(5, $record->items()->count());

        $paths = $record->items()->orderBy('remote_path')->pluck('remote_path')->all();
        $this->assertSame([
            'alice/1/database-alice_app.sql.gz',
            'alice/1/files.tar.gz',
            'alice/1/manifest.json',
            'alice/1/panelalpha.tar.gz',
            'alice/1/volume-dbdata.tar.gz',
        ], $paths);

        foreach ($record->items as $item) {
            $this->assertSame(64, strlen((string) ($item->details['sha256'] ?? '')));
        }

        $this->assertSame(5, count($storage->putKeys));
        $this->assertSame('alice/1/manifest.json', $storage->putKeys[4], 'the manifest goes up last');
        $this->assertSame(['sealed' => false], $record->manifest_encryption);
    }

    public function test_a_backup_tells_each_step_for_the_task_log(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $steps = [];
        $backup = (new BackupDouble($this->project($user), $record, new FakeStorage()))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            });

        $backup->run();

        $this->assertSame("Backing up 'alice' to the backup container '{$container->name}' ({$container->driver})", $steps[0]);
        $this->assertSame('Stopping the app, so its files, volumes and databases are captured as one', $steps[1]);
        $this->assertSame('Capturing the files, 1 volume (dbdata), 1 database (alice_app)', $steps[2]);
        $this->assertSame('Starting the app again', $steps[3]);
        $this->assertMatchesRegularExpression('/^Uploading 4 item\(s\), \d+(\.\d)? (B|KB), to the backup container$/', $steps[4]);
        $this->assertSame('Uploaded; the manifest lists each item with its checksum', $steps[5]);
        $this->assertCount(6, $steps);
    }

    /** An app stopped on request stays stopped through a backup, so the log does not say it is started. */
    public function test_a_backup_of_an_app_that_was_not_running_does_not_say_it_is_started_again(): void
    {
        $user = $this->makeUser('alice');
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan');
        $steps = [];
        $backup = (new BackupDouble($this->project($user), $record, new FakeStorage()))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            });
        $backup->appWasNotRunning = true;

        $backup->run();

        $this->assertSame('completed', $record->fresh()->backupStatus());
        $this->assertNotContains('Starting the app again', $steps);
        $this->assertSame('The app was not running, so it stays stopped', $steps[3]);
    }

    /** A restore of it would come up without that data, and nothing would have said so. */
    public function test_a_container_backup_names_each_anonymous_volume_it_leaves_out(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $steps = [];
        $backup = (new BackupDouble(new AnonymousVolumeProject($this->systemWithFreeSpace(), $user), $record, new FakeStorage()))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            });

        $backup->run();

        $warning = 'Anonymous volume f00bece10d30 (cache:/data) holds data that was not backed up.';
        $this->assertSame([$warning], $backup->warnings());
        $this->assertContains('Warning: ' . $warning, $steps);
        $this->assertSame('completed', $record->fresh()->backupStatus());
    }

    public function test_a_backup_without_the_volumes_warns_about_none(): void
    {
        $user = $this->makeUser('alice');
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan', contents: ['files' => true, 'databases' => false]);
        $backup = new BackupDouble(new AnonymousVolumeProject($this->systemWithFreeSpace(), $user), $record, new FakeStorage());

        $backup->run();

        $this->assertSame([], $backup->warnings());
    }

    public function test_files_a_live_site_changed_during_the_backup_are_named_in_the_task_log_and_the_backup_completes(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan');
        $steps = [];
        $backup = (new BackupDouble($this->project($user), $record, new FakeStorage()))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            });
        $backup->tarWarnings = ['tar: ./alice.example/public_html/loadtest: file changed as we read it'];

        $backup->run();

        $record = $backup->model()->fresh();
        $this->assertSame('completed', $record->backupStatus());
        $this->assertNull($record->error);
        $warning = array_search('Warning: 1 file(s) changed while they were archived; the backup holds them as they were read', $steps, true);
        $this->assertNotFalse($warning, implode("\n", $steps));
        $this->assertSame('tar: ./alice.example/public_html/loadtest: file changed as we read it', $steps[$warning + 1]);
    }

    public function test_a_long_list_of_changed_files_is_cut_short_in_the_task_log(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan');
        $steps = [];
        $backup = (new BackupDouble($this->project($user), $record, new FakeStorage()))
            ->reportingSteps(static function (string $line) use (&$steps): void {
                $steps[] = $line;
            });
        $backup->tarWarnings = array_map(
            static fn (int $n): string => "tar: ./alice.example/public_html/cache/{$n}.html: file changed as we read it",
            range(1, 25),
        );

        $backup->run();

        $this->assertSame('completed', $backup->model()->fresh()->backupStatus());
        $this->assertContains('Warning: 25 file(s) changed while they were archived; the backup holds them as they were read', $steps);
        $this->assertContains('tar: ./alice.example/public_html/cache/20.html: file changed as we read it', $steps);
        $this->assertNotContains('tar: ./alice.example/public_html/cache/21.html: file changed as we read it', $steps);
        $this->assertContains('... and 5 more', $steps);
    }

    public function test_postgresql_databases_are_items_of_their_own(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble($this->project($user), $record, $storage, pgsqlDatabases: ['alice_app']);

        $backup->run();

        $record = $backup->model()->fresh(['items']);
        $this->assertSame('completed', $record->backupStatus());
        $this->assertContains('dumpDatabase', $backup->calls);
        $this->assertContains('dumpPgsqlDatabase:alice_app', $backup->calls);
        $this->assertSame([
            'alice/1/database-alice_app.sql.gz',
            'alice/1/home.tar.gz',
            'alice/1/manifest.json',
            'alice/1/pgsql-database-alice_app.sql.gz',
        ], $record->items()->orderBy('remote_path')->pluck('remote_path')->all());
        $types = $record->items->map(static fn (BackupItem $item): string => $item->details['type'].':'.$item->details['name'])->sort()->values()->all();
        $this->assertSame(['database:alice_app', 'files:home', 'manifest:manifest', 'pgsql_database:alice_app'], $types);
    }

    public function test_put_failure_marks_backup_failed_and_cleans_up(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage(failPutOn: 2);
        $backup = $this->createBackup($user, $container, $storage);

        $record = $backup->model()->fresh();
        $this->assertSame('failed', $record->backupStatus());
        $this->assertNotNull($record->error);
        $this->assertSame(0, BackupItem::query()->count());
        $this->assertSame(['alice/1/'], $storage->deletePrefixCalls);
        $this->assertContains('composeStart', $backup->calls);
    }

    public function test_compose_start_failure_does_not_fail_backup(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $project = $this->project($user);
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble(
            $project,
            $record,
            $storage,
            composeStartThrows: true,
        );

        try {
            $backup->run();
        } catch (\Throwable) {
            $record->refresh();
        }

        $record->refresh();
        $this->assertSame('completed', $record->backupStatus());
        $this->assertNull($record->error);
        $this->assertSame(5, $record->items()->count());
        $this->assertContains('composeStart', $backup->calls);
        $this->assertSame(['put', 'put', 'put', 'put', 'put'], $storage->calls);
    }

    public function test_a_spent_budget_fails_before_snapshotting_and_starts_the_app_again(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $project = $this->project($user);
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble(
            $project,
            $record,
            $storage,
            deadline: new JobDeadline(microtime(true) - 5),
        );

        try {
            $backup->run();
        } catch (\Throwable) {
        }

        $record->refresh();
        $this->assertSame('failed', $record->backupStatus());
        $this->assertContains('composeStop', $backup->calls);
        $this->assertContains('composeStart', $backup->calls);
        $this->assertNotContains('tarProject', $backup->calls);
        $this->assertNotContains('tarVolume', $backup->calls);
        $this->assertNotContains('dumpDatabase', $backup->calls);
    }

    public function test_optional_storage_prefix_is_applied_to_object_keys(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer(['prefix' => 'backups']);
        $storage = new FakeStorage();
        $backup = $this->createBackup($user, $container, $storage);

        $paths = $backup->model()->items()->orderBy('remote_path')->pluck('remote_path')->all();
        foreach ($paths as $path) {
            $this->assertStringStartsWith('backups/alice/' . $backup->model()->id . '/', $path);
        }
    }

    public function test_classic_backup_contents_select_items(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $project = $this->project($user);

        $databasesOnly = BackupRecord::prepare($user, $container, 'artisan', ['files' => false, 'databases' => true]);
        try {
            (new BackupDouble($project, $databasesOnly, $storage))->run();
        } catch (\Throwable) {
        }
        $this->assertSame(
            ['alice/' . $databasesOnly->id . '/database-alice_app.sql.gz', 'alice/' . $databasesOnly->id . '/manifest.json'],
            $databasesOnly->fresh()->items()->orderBy('remote_path')->pluck('remote_path')->all(),
        );

        $filesOnly = BackupRecord::prepare($user, $container, 'artisan', ['files' => true, 'databases' => false]);
        try {
            (new BackupDouble($project, $filesOnly, $storage))->run();
        } catch (\Throwable) {
        }
        $this->assertSame(
            ['alice/' . $filesOnly->id . '/home.tar.gz', 'alice/' . $filesOnly->id . '/manifest.json'],
            $filesOnly->fresh()->items()->orderBy('remote_path')->pluck('remote_path')->all(),
        );
    }

    public function test_a_databases_only_backup_of_a_project_without_databases_fails_instead_of_holding_only_its_manifest(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan', ['files' => false, 'databases' => true]);
        $backup = new BackupDouble($this->project($user), $record, $storage, volumes: [], databases: []);

        $backup->run();

        $record = $record->fresh();
        $this->assertSame('failed', $record->backupStatus());
        $this->assertStringContainsString('Nothing to back up', (string) $record->error);
        $this->assertSame(0, $record->items()->count());
        $this->assertNotContains('tarHome', $backup->calls);
    }

    public function test_a_container_account_without_its_config_directory_has_no_config_item(): void
    {
        $user = $this->makeUser('alice');
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan');
        $backup = new BackupDouble($this->project($user), $record, new FakeStorage(), hasAccountConfig: false);

        $backup->run();

        $this->assertNotContains('tarAccountConfig', $backup->calls);
        $this->assertNotContains(
            'alice/' . $record->id . '/panelalpha.tar.gz',
            $record->fresh()->items()->pluck('remote_path')->all(),
        );
    }

    public function test_a_databases_only_container_backup_leaves_the_config_directory_out(): void
    {
        $user = $this->makeUser('alice');
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan', ['files' => false, 'databases' => true]);
        $backup = new BackupDouble($this->project($user), $record, new FakeStorage());

        $backup->run();

        $this->assertNotContains('tarAccountConfig', $backup->calls);
    }

    public function test_the_manifest_lists_every_other_item_with_its_checksum(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage();
        $backup = $this->createBackup($user, $this->makeContainer(), $storage);
        $record = $backup->model()->fresh(['items']);

        $manifest = json_decode($storage->objects['alice/1/manifest.json'], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $manifest['schema_version']);
        $listed = array_column($manifest['items'], 'sha256', 'file');
        foreach ($record->items as $item) {
            if (($item->details['type'] ?? null) === 'manifest') {
                continue;
            }
            $this->assertSame($item->details['sha256'], $listed[basename($item->remote_path)] ?? null);
        }
        $this->assertCount(4, $listed);
        $manifestItem = $record->items->first(static fn (BackupItem $item): bool => ($item->details['type'] ?? null) === 'manifest');
        $this->assertNotNull($manifestItem);
    }

    public function test_classic_backup_names_a_hyphenated_database_file(): void
    {
        $user = $this->makeUser('alice', template: 'default');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble(
            $this->project($user),
            $record,
            $storage,
            [['name' => 'dbdata', 'docker_name' => 'proj_dbdata']],
            ['alice_my-db'],
        );

        try {
            $backup->run();
        } catch (\Throwable) {
        }

        $paths = $record->fresh()->items()->orderBy('remote_path')->pluck('remote_path')->all();
        $this->assertContains('alice/' . $record->id . '/database-alice_my-db.sql.gz', $paths);
    }

    private function createBackup(User $user, BackupContainer $container, FakeStorage $storage): BackupDouble
    {
        $project = $this->project($user);
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble($project, $record, $storage);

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
            public function __construct(private string $engineRoot)
            {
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

    /**
     * A backup whose worker died (a core restart) is failed by the task reconciler, not by run(): what it had uploaded
     * goes as run() removes a failed backup's, so the failed row keeps no partial objects and counts no size.
     */
    public function test_an_interrupted_backup_is_failed_and_its_partial_upload_removed(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $record->saveBackupStatus('running');
        BackupItem::query()->create(['backup_id' => $record->id, 'remote_path' => 'alice/1/home.tar.gz', 'size_bytes' => 88080384, 'details' => []]);

        (new BackupDouble($this->project($user), $record, $storage))->failInterrupted('The worker stopped.');

        $record = $record->fresh();
        $this->assertSame('failed', $record->backupStatus());
        $this->assertSame('The worker stopped.', $record->error);
        $this->assertSame(['alice/1/'], $storage->deletePrefixCalls);
        $this->assertSame(0, BackupItem::query()->where('backup_id', $record->id)->count());
        $this->assertFalse(\App\Lib\Deploy\DeployLog\DeployLogger::isLockedFor('alice'), 'the lock is released again');
    }

    /** A dead run's settle also asks the stack to start what it left stopped; AppStackTest covers what that starts. */
    private const DEAD_RUN_SETTLE = ['discardVolumeScratch', 'composeStartIfLeftStopped'];

    /** The worker died with the app stopped for the capture: the reconciler's failInterrupted() starts it again. */
    public function test_a_backup_interrupted_while_the_app_is_stopped_starts_the_app_again(): void
    {
        $user = $this->makeUser('alice');
        $after = $this->interruptedDuringCapture($user);

        $this->assertSame(['composeStart', ...self::DEAD_RUN_SETTLE], $after->calls);
        $record = $after->model()->fresh();
        $this->assertSame('failed', $record->backupStatus());
        $this->assertArrayNotHasKey('app', $record->async_status ?? []);
    }

    public function test_an_interrupted_backup_leaves_an_app_stopped_on_request_stopped(): void
    {
        $user = $this->makeUser('alice');
        $after = $this->interruptedDuringCapture($user, static function (User $user): void {
            $user->markAppStoppedByRequest(true);
        });

        $this->assertSame(self::DEAD_RUN_SETTLE, $after->calls);
    }

    public function test_an_interrupted_backup_leaves_a_suspended_projects_app_stopped(): void
    {
        $user = $this->makeUser('alice');
        $after = $this->interruptedDuringCapture($user, static function (User $user): void {
            $user->status = 'suspended';
            $user->save();
        });

        $this->assertSame(self::DEAD_RUN_SETTLE, $after->calls);
    }

    public function test_an_interrupted_backup_starts_nothing_it_did_not_stop(): void
    {
        $user = $this->makeUser('alice');
        $after = $this->interruptedDuringCapture($user, stackRuns: false);

        $this->assertSame(self::DEAD_RUN_SETTLE, $after->calls);
    }

    /**
     * Runs a backup, then puts its row back as it was stored mid-capture, as a worker killed there leaves it, and
     * fails it as the task reconciler does, through a backup of its own as another process would.
     *
     * @param  (callable(User): void)|null  $meanwhile  what changes on the project before the reconciler runs
     */
    private function interruptedDuringCapture(User $user, ?callable $meanwhile = null, bool $stackRuns = true): BackupDouble
    {
        $record = BackupRecord::prepare($user, $this->makeContainer(), 'artisan');
        $backup = new BackupDouble($this->project($user), $record, new FakeStorage);
        $backup->stackRuns = $stackRuns;
        $stored = null;
        $backup->onCapture = static function () use ($record, &$stored): void {
            $stored = DB::table('backups')->where('id', $record->id)->first();
        };
        $backup->run();
        $this->assertNotNull($stored);
        DB::table('backups')->where('id', $record->id)->update((array) $stored);
        if ($meanwhile !== null) {
            $meanwhile($user->fresh());
        }

        $fresh = BackupRecord::query()->findOrFail($record->id);
        $after = new BackupDouble($this->project($user->fresh()), $fresh, new FakeStorage);
        $after->failInterrupted('The worker stopped.');

        return $after;
    }

    /** A failed backup whose cleanup fails is marked, so the hourly backup:failed:clean removes its objects later. */
    public function test_a_failed_backup_whose_cleanup_fails_is_marked_for_a_later_cleanup(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage(failPutOn: 2, deletePrefixFailureMessage: "Unable to list contents for 'alice/1'");
        $record = $this->createBackup($user, $this->makeContainer(), $storage)->model()->fresh();

        $this->assertSame('failed', $record->backupStatus());
        $this->assertStringContainsString("; cleanup failed: Unable to list contents for 'alice/1'", (string) $record->error);
        $this->assertSame('pending', $record->async_status['cleanup'] ?? null);
        $this->assertNotSame([], $storage->listFiles('alice/1/'));

        $clean = new FakeStorage;
        $ended = BackupRecord::prepare($user, $this->makeContainer(), 'artisan');
        (new BackupDouble($this->project($user), $ended, $clean))->failInterrupted('The worker stopped.');
        $this->assertArrayNotHasKey('cleanup', $ended->fresh()->async_status ?? [], 'a cleanup that worked leaves no mark');
    }

    /**
     * The hourly retry removes the marked backup's objects and its mark once the store answers, and keeps both while
     * it still refuses.
     */
    public function test_the_hourly_cleanup_removes_what_a_failed_backup_left_once_the_store_answers(): void
    {
        $user = $this->makeUser('alice');
        $storage = new FakeStorage(failPutOn: 2, deletePrefixFailureMessage: 'Unable to connect to host', failDeletePrefixOn: 1);
        $record = $this->createBackup($user, $this->makeContainer(), $storage)->model()->fresh();
        $this->assertNotSame([], $storage->listFiles('alice/1/'));
        $down = new FakeStorage(deletePrefixFailureMessage: 'Unable to connect to host');

        $this->app->instance(FailedBackupCleanup::class, $this->cleanupThrough($down));
        $this->assertSame(1, Artisan::call('backup:failed:clean'));
        $this->assertSame('pending', $record->fresh()->async_status['cleanup'] ?? null);

        $this->app->instance(FailedBackupCleanup::class, $this->cleanupThrough($storage));
        $this->assertSame(0, Artisan::call('backup:failed:clean'));

        $record = $record->fresh();
        $this->assertSame([], $storage->listFiles('alice/1/'));
        $this->assertSame(['alice/1/', 'alice/1/'], $storage->deletePrefixCalls);
        $this->assertArrayNotHasKey('cleanup', $record->async_status ?? []);
        $this->assertSame('failed', $record->backupStatus());
        $this->assertStringNotContainsString('cleanup failed', (string) $record->error);
        $this->assertSame(0, Artisan::call('backup:failed:clean'));
        $this->assertSame(['alice/1/', 'alice/1/'], $storage->deletePrefixCalls, 'a cleaned backup is not tried again');
    }

    private function cleanupThrough(FakeStorage $storage): FailedBackupCleanup
    {
        return new class($storage) extends FailedBackupCleanup
        {
            public function __construct(private readonly FakeStorage $fake) {}

            protected function storage(BackupContainer $container): BackupStorage
            {
                return $this->fake;
            }
        };
    }

    /** A process holding the account's lock may be that very backup, still uploading: its objects are left alone. */
    public function test_an_interrupted_backup_keeps_its_objects_while_the_lock_is_held(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $record->saveBackupStatus('running');
        BackupItem::query()->create(['backup_id' => $record->id, 'remote_path' => 'alice/1/home.tar.gz', 'size_bytes' => 10, 'details' => []]);

        $held = DeployLock::acquireFor('alice', DeployLock::HOLDER_BACKUP);
        try {
            (new BackupDouble($this->project($user), $record, $storage))->failInterrupted('The worker stopped.');
        } finally {
            $held->release();
        }

        $this->assertSame('failed', $record->fresh()->backupStatus());
        $this->assertSame([], $storage->deletePrefixCalls);
        $this->assertSame(1, BackupItem::query()->where('backup_id', $record->id)->count());
    }

    /**
     * While a backup runs, the account's deploy lock is held, so a deploy or
     * push started beside it fails instead of tarring a half-written project.
     * The lock is released when the backup ends.
     */
    public function test_a_backup_holds_and_releases_the_deploy_lock(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage(failPutOn: 1);
        $project = $this->project($user);
        $record = BackupRecord::prepare($user, $container, 'artisan');

        $heldDuringRun = null;
        $holderDuringRun = null;
        $backup = new BackupDouble(
            $project,
            $record,
            $storage,
            onComposeStop: function () use (&$heldDuringRun, &$holderDuringRun): void {
                $heldDuringRun = \App\Lib\Deploy\DeployLog\DeployLogger::isLockedFor('alice');
                $holderDuringRun = DeployLock::heldBy('alice');
            },
        );

        try {
            $backup->run();
        } catch (\Throwable) {
        }

        $this->assertTrue($heldDuringRun, 'the deploy lock was not held while the stack was stopped');
        $this->assertSame(DeployLock::HOLDER_BACKUP, $holderDuringRun, 'the lock does not name the backup holding it');
        $this->assertFalse(
            \App\Lib\Deploy\DeployLog\DeployLogger::isLockedFor('alice'),
            'the deploy lock was not released when the backup ended',
        );
    }

    /**
     * A deploy already holding the lock makes the backup fail with the lock
     * conflict rather than stopping the stack under the deploy.
     */
    public function test_a_backup_is_refused_while_a_deploy_holds_the_lock(): void
    {
        $user = $this->makeUser('alice');
        $container = $this->makeContainer();
        $storage = new FakeStorage();
        $project = $this->project($user);
        $record = BackupRecord::prepare($user, $container, 'artisan');
        $backup = new BackupDouble($project, $record, $storage);

        $deployLock = DeployLock::acquireFor('alice');

        try {
            $this->expectException(DeployAlreadyRunningException::class);
            $backup->run();
        } finally {
            $deployLock->release();
        }

        $this->assertNotContains('composeStop', $backup->calls);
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

/** @internal A container project with one anonymous volume holding data. */
final class AnonymousVolumeProject extends Project
{
    public function anonymousVolumeWarnings(string $missedBy = 'copied'): array
    {
        return ["Anonymous volume f00bece10d30 (cache:/data) holds data that was not {$missedBy}."];
    }
}
