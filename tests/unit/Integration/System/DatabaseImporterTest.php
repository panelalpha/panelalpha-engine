<?php

namespace Tests\Integration\System;

use App\Exceptions\NotFoundException;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseImporter;
use App\System\Services\Mysql\SsoAccount;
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

    private function project(): User
    {
        $user = new User;
        $user->username = 'shop';
        $user->setDetails(['UID' => 1001, 'GID' => 1002]);

        return $user;
    }

    private function importer(bool $successful, bool $provisions = true): DatabaseImporter
    {
        $mysql = new Mysql($this->recordingSystem($successful));
        $account = Mockery::mock(SsoAccount::class);
        if ($provisions) {
            $account->shouldReceive('provision')->once()->andReturn('sso_shop');
        } else {
            $account->shouldNotReceive('provision');
        }

        return new DatabaseImporter($mysql, $account);
    }

    private function recordingSystem(bool $successful): System
    {
        return new class($this->recorded, $successful, self::ENGINE_DIR) extends System
        {
            /** @param list<list<string>> $recorded */
            public function __construct(private array &$recorded, private bool $successful, private string $engineDir) {}

            public function engineDirPath(): string
            {
                return $this->engineDir;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->recorded[] = is_array($cmd) ? array_values($cmd) : [$cmd];

                return $this->successful ? FakeProcess::ok() : FakeProcess::failed('boom');
            }
        };
    }
}
