<?php

namespace Tests\Integration\Console;

use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\System;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\DatabaseExportHost;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * `pae mysql:database:export`: the dump is written for the project named on the
 * command line and printed as plain lines, and every failure exits 1.
 */
class MysqlDatabaseExportCommandTest extends TestCase
{
    use InMemoryDatabase;

    private string $name;

    private DatabaseExportHost $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->name = 'mx'.bin2hex(random_bytes(4));
        $this->host = new DatabaseExportHost(dumpContents: "-- Dump completed\n");
        $this->app->instance(System::class, $this->host);
    }

    protected function tearDown(): void
    {
        $this->host->discard();
        DeployLogger::deleteUserLogs($this->name);
        parent::tearDown();
    }

    public function test_the_exported_dump_and_its_digest_are_printed(): void
    {
        $this->projectWithDatabase();

        $exit = Artisan::call('mysql:database:export', ['project' => $this->name, 'database' => 'wp']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Exported {$this->name}_wp to /home/alice/exports/{$this->name}_wp-", $output);
        $this->assertStringContainsString('Size 18 bytes, sha256 '.hash('sha256', "-- Dump completed\n"), $output);
    }

    public function test_the_database_may_be_named_with_its_prefix(): void
    {
        $this->projectWithDatabase();

        $exit = Artisan::call('mysql:database:export', [
            'project' => $this->name,
            'database' => $this->name.'_wp',
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Exported {$this->name}_wp to ", Artisan::output());
    }

    public function test_a_table_option_dumps_that_table_alone(): void
    {
        $this->projectWithDatabase();

        $exit = Artisan::call('mysql:database:export', [
            'project' => $this->name,
            'database' => 'wp',
            '--table' => 'wp_posts',
        ]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("exports/{$this->name}_wp.wp_posts-", Artisan::output());
    }

    public function test_an_unknown_project_exits_1(): void
    {
        $exit = Artisan::call('mysql:database:export', ['project' => 'nobody', 'database' => 'wp']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("Project 'nobody' not found.", Artisan::output());
    }

    public function test_an_unknown_database_exits_1(): void
    {
        $this->projectWithDatabase();

        $exit = Artisan::call('mysql:database:export', ['project' => $this->name, 'database' => 'missing']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString("MySQL database 'missing' not found.", Artisan::output());
    }

    public function test_a_table_name_outside_the_grammar_exits_1(): void
    {
        $this->projectWithDatabase();

        $exit = Artisan::call('mysql:database:export', [
            'project' => $this->name,
            'database' => 'wp',
            '--table' => 'wp_posts; DROP DATABASE x',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Invalid table name', Artisan::output());
    }

    public function test_a_project_whose_deploy_lock_is_held_exits_1_without_dumping(): void
    {
        $this->projectWithDatabase();
        $lock = DeployLock::acquireFor($this->name, DeployLock::HOLDER_RESTORE);

        try {
            $exit = Artisan::call('mysql:database:export', ['project' => $this->name, 'database' => 'wp']);
        } finally {
            $lock->release();
        }

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('A restore is already running', Artisan::output());
        $this->assertSame([], $this->host->commands);
    }

    private function projectWithDatabase(): void
    {
        $user = $this->makeUser($this->name, [
            'mysql_prefix' => $this->name.'_',
            'UID' => 4242,
            'GID' => 4242,
        ]);
        $user->mysqlDatabases()->create(['database' => $this->name.'_wp']);
    }
}
