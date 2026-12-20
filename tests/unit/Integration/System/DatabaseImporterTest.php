<?php

namespace Tests\Integration\System;

use App\Exceptions\NotFoundException;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseImporter;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\SsoAccount;
use App\System\Services\Mysql\Tables;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * An import reads the dump as the project's Linux account and streams it into sites-db as the project's SSO account,
 * which every DEFINER in it is given to; neither step runs as root, and no password reaches a command line.
 */
class DatabaseImporterTest extends TestCase
{
    use InMemoryDatabase;

    private const ENGINE_DIR = '/opt/panelalpha/shared-hosting';

    /** @var list<list<string>> */
    private array $recorded = [];

    /** What sites-db hands back from a successful import. */
    private string $output = '';

    /** What a failed import prints on its error output. */
    private string $stderr = 'boom';

    /** @var list<string> databases gone after the import */
    private array $gone = [];

    /** @var list<string> databases already gone before the import */
    private array $missing = [];

    /** @var list<string> databases the importer created */
    private array $created = [];

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_the_dump_is_read_as_the_account_and_imported_as_the_sso_account(): void
    {
        $this->importer(successful: true)->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');

        $read = implode(' ', array_map('escapeshellarg', Privileged::account()->readRegularFile(1001, 1002, '/home/shop/dump.sql')));
        $load = Privileged::engineComposeLines(self::ENGINE_DIR)->sitesDbRestoreCopy('shop_db', 'shop_db', 'sso_shop');
        $this->assertSame([['bash', '-c', "set -o pipefail; {$read} | {$load}"]], $this->recorded);
        $this->assertStringContainsString("'account.readRegularFile' '--' '1001' '1002'", $read);
    }

    public function test_a_failed_import_carries_the_server_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('database import failed: boom');

        $this->importer(successful: false)->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');
    }

    /** A successful import left its task with no log line at all, so nothing said what it loaded or what MySQL warned of. */
    public function test_a_successful_import_logs_its_tables_rows_and_warnings(): void
    {
        $this->output = "Warning (Code 1265): Data truncated for column 'note' at row 2\nwarnings 3\n";
        $logged = [];

        $this->importer(successful: true, tables: ['orders' => ['rows' => 2, 'exact' => true], 'products' => ['rows' => 40, 'exact' => false]])
            ->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql', function (string $line, string $level) use (&$logged): void {
                $logged[] = [$level, $line];
            });

        $this->assertSame([
            ['info', 'Importing /home/shop/dump.sql into shop_db as the MySQL user sso_shop'],
            ['info', 'Imported into shop_db: 2 tables, about 42 rows'],
            ['info', 'orders: 2 rows'],
            ['info', 'products: about 40 rows'],
            ['warning', '3 warnings'],
            ['warning', "Warning (Code 1265): Data truncated for column 'note' at row 2"],
            ['warning', '2 more warnings'],
        ], $logged);
    }

    /** With LOCAL INFILE off the client stops the dump with an error that does not say which statement it refused. */
    public function test_a_dump_that_runs_load_data_local_infile_fails_by_name(): void
    {
        $this->stderr = "ERROR 4166 (HY000) at line 2: The used command is not allowed because the MariaDB server or client has disabled the local infile capability\n";

        try {
            $this->importer(successful: false)->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');
            $this->fail('the import should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('database import failed: the dump runs LOAD DATA LOCAL INFILE, which an import does not run', $e->getMessage());
            $this->assertStringContainsString('ERROR 4166 (HY000) at line 2', $e->getMessage());
        }
    }

    /** The import account may drop a database it holds: the import fails, and the engine lists no database that is gone. */
    public function test_a_dump_that_drops_the_database_it_was_imported_into_fails_and_the_database_is_made_again(): void
    {
        $this->gone = ['shop_db'];
        $logged = [];

        try {
            $this->importer(successful: true)->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql', function (string $line, string $level) use (&$logged): void {
                $logged[] = [$level, $line];
            });
            $this->fail('an import that dropped its database should fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('the dump dropped shop_db', $e->getMessage());
        }

        $this->assertSame(['shop_db'], $this->created);
        $this->assertNotContains(['info', 'No warnings'], $logged);
    }

    public function test_a_dump_that_drops_another_database_of_the_project_fails_naming_it(): void
    {
        $this->bootInMemoryDatabase();
        $user = $this->makeUser('shop', ['UID' => 1001, 'GID' => 1002]);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_db']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_logs']);
        $this->gone = ['shop_logs'];

        try {
            $this->importer(successful: true)->import($user, new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');
            $this->fail('an import that dropped a database of the project should fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('the dump dropped shop_logs', $e->getMessage());
        }

        $this->assertSame(['shop_logs'], $this->created);
    }

    /**
     * A database of the project the server no longer had before the import, as an earlier import that dropped its own
     * database leaves it, failed every later import into another database as if this dump had dropped it.
     */
    public function test_a_database_already_missing_before_the_import_is_not_blamed_on_the_dump(): void
    {
        $this->bootInMemoryDatabase();
        $user = $this->makeUser('shop', ['UID' => 1001, 'GID' => 1002]);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_db']);
        MysqlDatabase::query()->create(['user_id' => $user->id, 'database' => 'shop_x']);
        $this->missing = ['shop_x'];
        $logged = [];

        $this->importer(successful: true)->import($user, new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql', function (string $line, string $level) use (&$logged): void {
            $logged[] = [$level, $line];
        });

        $this->assertSame([], $this->created);
        $this->assertContains(['info', 'No warnings'], $logged);
    }

    public function test_the_import_account_holds_the_target_database_alone_until_the_import_ends(): void
    {
        $account = Mockery::mock(SsoAccount::class);
        $project = $this->project();
        $account->shouldReceive('provision')->once()->with($project, 'shop_db')->ordered()->andReturn('sso_shop');
        $account->shouldReceive('endImport')->once()->with($project)->ordered();

        $this->importer(successful: true, account: $account)->import($project, new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');
    }

    public function test_a_failed_import_gives_the_account_its_databases_back(): void
    {
        $account = Mockery::mock(SsoAccount::class);
        $account->shouldReceive('provision')->once()->andReturn('sso_shop');
        $account->shouldReceive('endImport')->once();

        try {
            $this->importer(successful: false, account: $account)->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');
            $this->fail('the import should have failed');
        } catch (\RuntimeException) {
        }
    }

    /** The account reads the file through a descriptor the broker opened, so the read failed naming /proc/self/fd/N. */
    public function test_a_file_the_account_cannot_read_fails_naming_the_file(): void
    {
        $this->stderr = "cat: /proc/self/fd/7: Permission denied\n";

        try {
            $this->importer(successful: false)->import($this->project(), new MysqlDatabase(['database' => 'shop_db']), '/home/shop/dump.sql');
            $this->fail('the import should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                "database import failed: the project's account cannot read /home/shop/dump.sql (Permission denied). Nothing was imported.",
                $e->getMessage(),
            );
        }
    }

    public function test_an_invalid_database_name_never_reaches_a_shell(): void
    {
        try {
            $this->importer(successful: true, provisions: false)
                ->import($this->project(), new MysqlDatabase(['database' => 'shop;db']), '/home/shop/dump.sql');
            $this->fail('an invalid name should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertSame('Invalid database name', $e->getMessage());
        }

        $this->assertSame([], $this->recorded);
    }

    public function test_a_queued_import_of_a_deleted_project_fails_before_any_shell(): void
    {
        $this->bootInMemoryDatabase();

        try {
            $this->importer(successful: true, provisions: false)->importByName('gone', 'gone_db', '/home/gone/dump.sql');
            $this->fail('a deleted project should not be imported into');
        } catch (NotFoundException $e) {
            $this->assertSame("Project 'gone' not found.", $e->getMessage());
        }

        $this->assertSame([], $this->recorded);
    }

    public function test_a_queued_import_of_a_database_the_project_no_longer_owns_fails_before_any_shell(): void
    {
        $this->bootInMemoryDatabase();
        $this->makeUser('shop', ['mysql_prefix' => 'shop_']);

        try {
            $this->importer(successful: true, provisions: false)->importByName('shop', 'shop_db', '/home/shop/dump.sql');
            $this->fail('a database the project does not own should not be imported into');
        } catch (NotFoundException $e) {
            $this->assertSame("MySQL database 'shop_db' not found.", $e->getMessage());
        }

        $this->assertSame([], $this->recorded);
    }

    /** A suspend refuses while an import is queued; one queued as the project was being suspended writes nothing. */
    public function test_a_queued_import_into_a_project_suspended_since_fails_before_any_shell(): void
    {
        $this->bootInMemoryDatabase();
        $user = $this->makeUser('shop', ['mysql_prefix' => 'shop_', 'UID' => 1001, 'GID' => 1002]);
        $user->mysqlDatabases()->create(['database' => 'shop_db']);
        $user->status = 'suspended';
        $user->save();

        try {
            $this->importer(successful: true, provisions: false)->importByName('shop', 'shop_db', '/home/shop/dump.sql');
            $this->fail('a suspended project should not be imported into');
        } catch (\RuntimeException $e) {
            $this->assertSame("Project 'shop' was suspended before the import started. Nothing was imported.", $e->getMessage());
        }

        $this->assertSame([], $this->recorded);
    }

    private function project(): User
    {
        $user = new User;
        $user->username = 'shop';
        $user->setDetails(['UID' => 1001, 'GID' => 1002]);

        return $user;
    }

    /** @param array<string, array{rows: int, exact: bool}> $tables what counting the database's rows answers */
    private function importer(bool $successful, bool $provisions = true, array $tables = [], ?SsoAccount $account = null): DatabaseImporter
    {
        $imported = fn (): bool => $this->recorded !== [];
        $mysql = new class($this->recordingSystem($successful), $tables, $this->gone, $this->missing, $imported, $this->created) extends Mysql
        {
            /**
             * @param  array<string, array{rows: int, exact: bool}>  $counts
             * @param  list<string>  $gone
             * @param  list<string>  $missing
             * @param  \Closure(): bool  $imported
             * @param  list<string>  $created
             */
            public function __construct(System $system, private readonly array $counts, private readonly array $gone, private readonly array $missing, private readonly \Closure $imported, private array &$created)
            {
                parent::__construct($system);
            }

            public function databases(): Databases
            {
                return new class($this->gone, $this->missing, $this->imported, $this->created) extends Databases
                {
                    /**
                     * @param  list<string>  $gone
                     * @param  list<string>  $missing
                     * @param  \Closure(): bool  $imported
                     * @param  list<string>  $created
                     */
                    public function __construct(private readonly array $gone, private readonly array $missing, private readonly \Closure $imported, private array &$created) {}

                    /** A database the dump drops is there until the import has run. */
                    public function databaseExists(string $name): bool
                    {
                        return ! in_array($name, $this->missing, true)
                            && ! (($this->imported)() && in_array($name, $this->gone, true));
                    }

                    public function createDatabase(string $name): void
                    {
                        $this->created[] = $name;
                    }
                };
            }

            public function tables(): Tables
            {
                return new class($this->counts) extends Tables
                {
                    /** @param array<string, array{rows: int, exact: bool}> $counts */
                    public function __construct(private readonly array $counts) {}

                    /** @return array<string, array{rows: int, exact: bool}> */
                    public function rowCounts(string $database, float $seconds): array
                    {
                        return $this->counts;
                    }
                };
            }
        };
        if ($account === null) {
            $account = Mockery::mock(SsoAccount::class);
            if ($provisions) {
                $account->shouldReceive('provision')->once()->andReturn('sso_shop');
            } else {
                $account->shouldNotReceive('provision');
            }
            $account->shouldReceive('endImport');
        }

        return new DatabaseImporter($mysql, $account);
    }

    private function recordingSystem(bool $successful): System
    {
        return new class($this->recorded, $successful, self::ENGINE_DIR, $this->output, $this->stderr) extends System
        {
            /** @param list<list<string>> $recorded */
            public function __construct(
                private array &$recorded,
                private bool $successful,
                private string $engineDir,
                private string $output,
                private string $stderr,
            ) {}

            public function engineDirPath(): string
            {
                return $this->engineDir;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->recorded[] = is_array($cmd) ? array_values($cmd) : [$cmd];

                return $this->successful ? FakeProcess::ok($this->output) : FakeProcess::failed($this->stderr);
            }
        };
    }
}
