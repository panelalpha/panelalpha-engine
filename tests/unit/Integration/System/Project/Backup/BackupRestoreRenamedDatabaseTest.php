<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * An in-place restore of a backup taken before the site's database was renamed restores into the database the site
 * uses now, and wp-config.php keeps naming a database the account's user has a grant on.
 */
class BackupRestoreRenamedDatabaseTest extends TestCase
{
    use InMemoryDatabase;

    /** @var \ArrayObject<int, list<string>> */
    private \ArrayObject $ran;

    private string $engineDir;

    /** @var list<string> DB_NAME as the site reads it, one answer per read; the last one repeats */
    public array $dbNameReads = [];

    /** @var list<string> */
    public array $pointedAt = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->ran = new \ArrayObject;
        $this->engineDir = sys_get_temp_dir().'/pa-restore-renamed-db-'.bin2hex(random_bytes(4));
        mkdir($this->engineDir.'/homes/alice', 0755, true);
        $this->app->instance(SiteDatabase::class, new class($this) extends SiteDatabase
        {
            public function __construct(private readonly BackupRestoreRenamedDatabaseTest $test) {}

            public function nameOf(User $user): ?string
            {
                return count($this->test->dbNameReads) > 1 ? array_shift($this->test->dbNameReads) : ($this->test->dbNameReads[0] ?? null);
            }

            public function pointAt(User $user, string $database): void
            {
                $this->test->pointedAt[] = $database;
                $this->test->dbNameReads = [$database];
            }
        });
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->engineDir));
        parent::tearDown();
    }

    public function test_a_database_only_restore_goes_into_the_database_under_its_new_name(): void
    {
        $this->dbNameReads = ['alice_renamed'];

        $restore = $this->restore(['files' => false, 'volumes' => [], 'databases' => ['alice_app']], ['alice_renamed']);

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertContains('restoreDatabase:alice_renamed', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_app', $restore->calls, 'the dump went into a database nothing uses');
        $this->assertNotContains('createDatabase:alice_app', $restore->calls);
    }

    public function test_a_restore_with_the_files_points_the_site_back_at_the_database_it_runs_on(): void
    {
        // Before the restore the site runs on alice_renamed; the restored wp-config.php names alice_app.
        $this->dbNameReads = ['alice_renamed', 'alice_app'];

        $restore = $this->restore([], ['alice_renamed']);

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertContains('restoreDatabase:alice_renamed', $restore->calls);
        $this->assertSame(['alice_renamed'], $this->pointedAt, 'wp-config.php was left naming a database the account cannot use');
    }

    public function test_a_database_under_the_name_it_was_backed_up_with_is_restored_as_before(): void
    {
        $this->dbNameReads = ['alice_app'];

        $restore = $this->restore([], ['alice_app']);

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertSame([], $this->pointedAt);
    }

    public function test_a_deleted_database_of_several_is_restored_under_its_own_name(): void
    {
        $this->dbNameReads = ['alice_renamed'];

        $restore = $this->restore(['files' => false, 'volumes' => [], 'databases' => ['alice_app']], ['alice_renamed'], ['alice_app', 'alice_crm']);

        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_renamed', $restore->calls, 'the dump of another database went over the site');
    }

    public function test_a_dump_that_is_not_wordpress_is_restored_under_its_own_name(): void
    {
        $this->dbNameReads = ['alice_wp'];

        $restore = $this->restore([], ['alice_wp'], ['alice_app'], "CREATE TABLE `invoices` (\n");

        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_wp', $restore->calls, 'the dump of another database went over the site');
    }

    /**
     * Any project's database renamed through the engine, not only a WordPress site's: the old name was made again beside
     * it, took the dump, and the project kept its data as it was while the restore answered success.
     */
    public function test_a_database_the_engine_renamed_is_restored_into_its_new_name(): void
    {
        $restore = $this->restore(
            ['files' => false, 'volumes' => [], 'databases' => ['alice_db1']],
            ['alice_db2'],
            ['alice_db1'],
            "CREATE TABLE `invoices` (\n",
            renamedFrom: ['alice_db2' => ['alice_db1']],
        );

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertContains('restoreDatabase:alice_db2', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_db1', $restore->calls);
        $this->assertSame(['alice_db2'], MysqlDatabase::query()->pluck('database')->all(), 'the old name came back beside the renamed one');
    }

    public function test_a_name_the_project_uses_again_keeps_its_own_dump(): void
    {
        $restore = $this->restore(
            ['files' => false, 'volumes' => [], 'databases' => ['alice_db1']],
            ['alice_db1', 'alice_db2'],
            ['alice_db1'],
            "CREATE TABLE `invoices` (\n",
            renamedFrom: ['alice_db2' => ['alice_db1'], 'alice_db1' => []],
        );

        $this->assertContains('restoreDatabase:alice_db1', $restore->calls);
        $this->assertNotContains('restoreDatabase:alice_db2', $restore->calls);
    }

    /** It was made past the project's MySQL database limit, which a create of the same database is refused for. */
    public function test_a_database_that_would_go_past_the_limit_is_not_made_again(): void
    {
        $restore = $this->restore(
            ['files' => false, 'volumes' => [], 'databases' => ['alice_app']],
            ['alice_other'],
            ['alice_app'],
            "CREATE TABLE `invoices` (\n",
            renamedFrom: ['alice_other' => []],
            databaseLimit: 1,
        );

        $record = $restore->model()->fresh();
        $this->assertSame('failed', $record->restoreStatus());
        $this->assertStringContainsString('MySQL databases limit of 1', (string) $record->error);
        $this->assertNotContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertSame(['alice_other'], MysqlDatabase::query()->pluck('database')->all());
    }

    public function test_a_database_made_again_within_the_limit_is_restored_as_before(): void
    {
        $restore = $this->restore(
            ['files' => false, 'volumes' => [], 'databases' => ['alice_app']],
            ['alice_other'],
            ['alice_app'],
            "CREATE TABLE `invoices` (\n",
            renamedFrom: ['alice_other' => []],
            databaseLimit: 2,
        );

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
    }

    /** DB_NAME is the project's own to write, so it never picks a database another project has. */
    public function test_a_site_naming_another_projects_database_does_not_restore_into_it(): void
    {
        $this->dbNameReads = ['bob_wp'];

        $restore = $this->restore(['files' => false, 'volumes' => [], 'databases' => ['alice_app']], [], othersRows: ['bob_wp']);

        $this->assertNotContains('restoreDatabase:bob_wp', $restore->calls, 'the dump went over another project\'s database');
        $this->assertContains('restoreDatabase:alice_app', $restore->calls);
        $this->assertSame([], $this->rowsOf('alice', 'bob_wp'), 'the other project\'s database was recorded as this one\'s');
    }

    /** @return list<array{0: string, 1: ?string}> */
    public static function databasesNotTheProjects(): array
    {
        return [
            'another project\'s' => ['bob_wp', null],
            'the server\'s own' => ['mysql', null],
            'outside its prefix' => ['carol_shop', 'alice_'],
        ];
    }

    #[DataProvider('databasesNotTheProjects')]
    public function test_a_restore_does_not_take_a_database_that_is_not_the_projects(string $database, ?string $prefix): void
    {
        $restore = $this->restore(
            ['files' => false, 'volumes' => [], 'databases' => [$database]],
            [],
            [$database],
            "CREATE TABLE `invoices` (\n",
            othersRows: ['bob_wp'],
            prefix: $prefix,
        );

        $record = $restore->model()->fresh();
        $this->assertSame('failed', $record->restoreStatus());
        $this->assertStringContainsString("The database {$database} is not one of this project's", (string) $record->error);
        $this->assertNotContains('restoreDatabase:'.$database, $restore->calls);
        $this->assertSame([], $this->rowsOf('alice', $database));
    }

    /** A container project's restore goes through the same check before anything is loaded. */
    #[DataProvider('databasesNotTheProjects')]
    public function test_a_container_restore_does_not_take_a_database_that_is_not_the_projects(string $database, ?string $prefix): void
    {
        $restore = $this->restore(
            ['files' => false, 'volumes' => [], 'databases' => [$database]],
            [],
            [$database],
            "CREATE TABLE `invoices` (\n",
            othersRows: ['bob_wp'],
            prefix: $prefix,
            template: 'dind',
        );

        $record = $restore->model()->fresh();
        $this->assertSame('failed', $record->restoreStatus());
        $this->assertStringContainsString("The database {$database} is not one of this project's", (string) $record->error);
        $this->assertNotContains('restoreDatabase:'.$database, $restore->calls);
        $this->assertSame([], $this->rowsOf('alice', $database));
    }

    /** @return list<string> */
    private function rowsOf(string $username, string $database): array
    {
        return MysqlDatabase::query()
            ->where('database', $database)
            ->whereIn('user_id', User::query()->where('username', $username)->pluck('id'))
            ->pluck('database')
            ->all();
    }

    /**
     * @param  array<string, mixed>  $only
     * @param  list<string>  $rows  the MySQL databases the project has when it is restored
     * @param  list<string>  $backedUp  the MySQL databases in the backup
     * @param  array<string, list<string>>  $renamedFrom  database rows made for the project, each with the names it had
     * @param  list<string>  $othersRows  the MySQL databases another project has
     * @param  string  $template  `default` for PHP hosting, `dind` for a container project
     */
    private function restore(
        array $only,
        array $rows,
        array $backedUp = ['alice_app'],
        string $dump = "-- dump\nCREATE TABLE `wp_options` (\n",
        array $renamedFrom = [],
        ?int $databaseLimit = null,
        array $othersRows = [],
        ?string $prefix = null,
        string $template = 'default',
    ): BackupDouble {
        $details = ['template' => $template, 'UID' => 1001, 'GID' => 1002];
        $user = $this->makeUser('alice', $prefix === null ? $details : [...$details, 'mysql_prefix' => $prefix], 'alice.test');
        if ($othersRows !== []) {
            $bob = $this->makeUser('bob', ['template' => 'default', 'UID' => 1003, 'GID' => 1004], 'bob.test');
            foreach ($othersRows as $database) {
                MysqlDatabase::query()->create(['user_id' => $bob->id, 'database' => $database]);
            }
        }
        if ($databaseLimit !== null) {
            $user->setMysqlDatabasesLimit($databaseLimit);
            $user->save();
        }
        foreach ($renamedFrom as $database => $names) {
            MysqlDatabase::query()->create([
                'user_id' => $user->id,
                'database' => $database,
                'details' => $names === [] ? null : ['renamed_from' => $names],
            ]);
        }
        $container = BackupContainer::query()->create(['name' => 'local', 'driver' => 'local', 'location' => '/tmp/backups']);
        $storage = new FakeStorage;
        $project = new Project($this->system(), $user);

        $created = new BackupDouble($project, BackupRecord::prepare($user, $container, 'artisan'), $storage, databases: $backedUp);
        $created->dumpContents = $dump;
        $created->run();

        $restore = new BackupDouble($project, $created->model()->fresh(['items']), $storage);
        $restore->databaseRows = $rows;
        $restore->restore($only, [], true);

        return $restore;
    }

    private function system(): System
    {
        return new class($this->engineDir, $this->ran) extends System
        {
            /** @param \ArrayObject<int, list<string>> $ran */
            public function __construct(private string $engineDir, private \ArrayObject $ran) {}

            public function engineDirPath(): string
            {
                return $this->engineDir;
            }

            public function homesDirPath(): string
            {
                return $this->engineDir.'/homes';
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function assertFreeSpace(int $bytes): void {}
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->ran[] = (array) $cmd;

                return '';
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->ran[] = (array) $cmd;

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->ran[] = (array) $cmd;
                $process = new Process(['true']);
                $process->run();

                return $process;
            }
        };
    }
}
