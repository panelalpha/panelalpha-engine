<?php

namespace Tests\Integration\System;

use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System\Services\Mysql\DatabaseExporter;
use Tests\Support\DatabaseExportHost;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A database export dumps one database into `~/exports`, hands the file to the
 * account that owns the home, and reports what it wrote. Nothing it writes goes
 * into the home as root, and a failure leaves no dump behind.
 */
class DatabaseExporterTest extends TestCase
{
    use InMemoryDatabase;

    private string $name;

    private User $user;

    /** @var list<DatabaseExportHost> */
    private array $hosts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->name = 'dx'.bin2hex(random_bytes(4));
        $this->user = $this->makeUser($this->name, [
            'mysql_prefix' => $this->name.'_',
            'UID' => 4242,
            'GID' => 4242,
        ]);
        $this->user->mysqlDatabases()->create(['database' => $this->name.'_wp']);
        $this->user->refresh();
    }

    protected function tearDown(): void
    {
        foreach ($this->hosts as $host) {
            $host->discard();
        }
        DeployLogger::deleteUserLogs($this->name);
        parent::tearDown();
    }

    public function test_the_dump_lands_in_the_exports_directory_of_the_home(): void
    {
        $result = $this->exporter($this->host())->export($this->database());

        $this->assertMatchesRegularExpression(
            '#^/home/alice/exports/'.$this->name.'_wp-\d{8}T\d{6}Z\.sql\.gz$#',
            $result->path,
        );
    }

    public function test_the_result_reports_the_size_and_the_digest_of_the_dump(): void
    {
        $result = $this->exporter($this->host(dumpContents: 'the dump'))->export($this->database());

        $this->assertSame(8, $result->sizeBytes);
        $this->assertSame(hash('sha256', 'the dump'), $result->sha256);
        $this->assertSame(
            ['path' => $result->path, 'size_bytes' => 8, 'sha256' => $result->sha256],
            $result->details(),
        );
    }

    public function test_the_account_writes_its_own_copy_from_a_dump_staged_in_the_exchange(): void
    {
        $host = $this->host();

        $result = $this->exporter($host)->export($this->database());

        $copies = $host->valuesOf('account.writeCopy');
        $this->assertCount(1, $copies);
        [$uid, $gid, $staged, $partial] = $copies[0];
        $this->assertSame(['4242', '4242'], [$uid, $gid]);
        $this->assertStringStartsWith($host->exchange.'/pa-db-export-', $staged);
        $this->assertSame('/home/alice/exports', dirname($partial));
        $this->assertStringEndsWith('.part', $partial);
        $this->assertSame([['4242', '4242', $partial, $result->path, '/home/alice']], $host->valuesOf('account.renameOver'));
        $this->assertFileDoesNotExist($staged, 'the staged copy is removed once installed');
    }

    public function test_the_dump_is_closed_to_everyone_but_the_account_before_it_is_renamed_into_place(): void
    {
        $host = $this->host();

        $result = $this->exporter($host)->export($this->database());

        $partial = $host->valuesOf('account.writeCopy')[0][3];
        $this->assertLessThan(
            $this->position($host, 'account.renameOver', ['4242', '4242', $partial, $result->path, '/home/alice']),
            $this->position($host, 'account.setMode', ['4242', '4242', $partial, '0600']),
        );
    }

    public function test_the_engine_creates_the_exports_directory_and_hands_it_to_the_account(): void
    {
        $host = $this->host();

        $this->exporter($host)->export($this->database());

        $this->assertSame('4242:4242', $host->valuesOf('files.changeOwner')[0][0]);
        $renamed = $host->valuesOf('account.renameInHome');
        $this->assertCount(1, $renamed);
        $this->assertSame('/home/alice/exports', $renamed[0][array_key_last($renamed[0])]);
        $this->assertContains(['4242', '4242', '/home/alice/exports', '0700'], $host->valuesOf('account.setMode'));
    }

    public function test_an_existing_exports_directory_is_not_created_again(): void
    {
        $host = $this->host();
        $host->directories[] = '/home/alice/exports';

        $this->exporter($host)->export($this->database());

        $this->assertSame([], $host->valuesOf('files.makeDirectory'));
        $this->assertSame([], $host->valuesOf('account.renameInHome'));
    }

    public function test_one_table_is_named_in_the_destination_and_dumped_alone(): void
    {
        $host = $this->host();
        $dumped = [];

        $host->duringDump = function (string $database, ?string $table) use (&$dumped): void {
            $dumped = [$database, $table];
        };

        $result = $this->exporter($host)->export($this->database(), 'wp_posts');

        $this->assertSame([$this->name.'_wp', 'wp_posts'], $dumped);
        $this->assertStringContainsString('/exports/'.$this->name.'_wp.wp_posts-', $result->path);
    }

    public function test_a_failed_dump_installs_nothing(): void
    {
        $host = $this->host();
        $host->dumpFails = true;

        try {
            $this->exporter($host)->export($this->database());
            $this->fail('the dump should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('mysqldump failed: boom', $e->getMessage());
        }

        $this->assertSame([], $host->commands);
        $this->assertSame([], glob($host->exchange.'/*'));
    }

    public function test_a_staged_dump_that_cannot_be_installed_fails_the_export_and_leaves_no_partial(): void
    {
        $host = $this->host();
        $host->answers['account.writeCopy'] = FakeProcess::failed('Disk quota exceeded');

        try {
            $this->exporter($host)->export($this->database());
            $this->fail('the install should have failed');
        } catch (\Exception $e) {
            $this->assertStringContainsString('The project has reached its disk space or file limit', $e->getMessage());
        }

        $partial = $host->valuesOf('account.writeCopy')[0][3];
        $this->assertSame([['4242', '4242', $partial]], $host->valuesOf('account.removeFile'));
        $this->assertSame([], $host->valuesOf('account.renameOver'));
        $this->assertSame([], glob($host->exchange.'/*'));
    }

    /** A file where ~/exports goes, which the account can make over SFTP: the task named the engine's write stage. */
    public function test_an_exports_directory_that_cannot_be_put_in_place_names_only_the_tenants_path(): void
    {
        $host = $this->host();
        $host->answers['account.renameInHome'] = FakeProcess::failed('Not a directory');

        try {
            $this->exporter($host)->export($this->database());
            $this->fail('the export should have failed');
        } catch (\Exception $e) {
            $this->assertStringContainsString("'/home/alice/exports'", $e->getMessage());
            $this->assertStringContainsString('Not a directory', $e->getMessage());
            $this->assertStringNotContainsString('.panelalpha-write-stage', $e->getMessage());
        }
    }

    public function test_a_full_disk_is_refused_before_the_dump_runs(): void
    {
        $host = $this->host(freeBytes: 512 * 1024, databaseBytes: 4096 * 1024);
        $dumped = false;
        $host->duringDump = function () use (&$dumped): void {
            $dumped = true;
        };

        try {
            $this->exporter($host)->export($this->database());
            $this->fail('the export should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Insufficient free space', $e->getMessage());
        }

        $this->assertFalse($dumped);
        $this->assertSame([], $host->commands);
    }

    public function test_an_invalid_table_name_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid table name');

        $this->exporter($this->host())->export($this->database(), 'wp_posts; DROP DATABASE x');
    }

    public function test_the_export_holds_the_deploy_lock_while_it_reads(): void
    {
        $host = $this->host();
        $held = null;

        $host->duringDump = function () use (&$held): void {
            $held = DeployLock::heldBy($this->name);
        };

        $this->exporter($host)->export($this->database());

        $this->assertSame(DeployLock::HOLDER_DB_EXPORT, $held);
        $this->assertNull(DeployLock::heldBy($this->name), 'and released afterwards');
    }

    public function test_a_held_lock_refuses_the_export_before_anything_is_dumped(): void
    {
        $host = $this->host();
        $lock = DeployLock::acquireFor($this->name, DeployLock::HOLDER_BACKUP);

        try {
            $this->exporter($host)->export($this->database());
            $this->fail('the export should have been refused');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('A backup is already running', $e->getMessage());
        } finally {
            $lock->release();
        }

        $this->assertSame([], $host->commands);
    }

    private function host(
        int $freeBytes = 1024 * 1024 * 1024,
        int $databaseBytes = 1024,
        string $dumpContents = "-- Dump completed\n",
    ): DatabaseExportHost {
        return $this->hosts[] = new DatabaseExportHost(
            freeBytes: $freeBytes,
            databaseBytes: $databaseBytes,
            dumpContents: $dumpContents,
        );
    }

    private function exporter(DatabaseExportHost $host): DatabaseExporter
    {
        return new DatabaseExporter($host->mysql(), $this->user->project($host));
    }

    /** @param list<string> $values */
    private function position(DatabaseExportHost $host, string $action, array $values): int
    {
        foreach ($host->commands as $i => $command) {
            if (is_array($command) && LocalRoot::action($command) === $action && LocalRoot::values($command) === $values) {
                return $i;
            }
        }

        $this->fail("{$action} was not asked for with ".json_encode($values));
    }

    private function database(): MysqlDatabase
    {
        /** @var MysqlDatabase */
        return $this->user->mysqlDatabases()->getQuery()->where('database', $this->name.'_wp')->first()
            ?? $this->fail('the project has its database');
    }
}
