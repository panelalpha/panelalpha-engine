<?php

namespace Tests\Integration\System;

use App\Exceptions\MysqlDatabaseInUseException;
use App\Models\MysqlDatabase;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Mysql\DatabaseRenamer;
use App\System\Services\Mysql\Databases;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LockedTableSitesDb;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A rename of a database while another connection keeps one of its tables locked: the move waits only so long, then
 * fails having moved nothing, and the rename is undone instead of landing whenever the lock is released.
 */
class DatabaseRenamerLockedTableTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_rename_behind_a_table_lock_fails_in_time_and_leaves_the_database_as_it_was(): void
    {
        $user = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $user->mysqlUsers()->create(['user' => 'shop_user']);
        /** @var MysqlDatabase $row */
        $row = $user->mysqlDatabases()->create(['database' => 'shop_old']);
        $user->refresh();

        $sitesDb = new LockedTableSitesDb('shop_old');
        $mysql = $this->mysqlOn($sitesDb);
        $mysql->grants = ['shop_user' => ['shop_old' => 'ALL PRIVILEGES']];

        try {
            (new DatabaseRenamer($mysql, new DatabaseCopier($mysql)))->rename($user, $row, 'shop_new');
            $this->fail('the rename should have failed while the table is locked');
        } catch (MysqlDatabaseInUseException $e) {
            $this->assertStringContainsString("MySQL database 'shop_old' is in use", $e->getMessage());
        }

        $this->assertSame([], $sitesDb->ranOnceTheLockWasReleased, 'the move was left waiting and ran once the lock was released');
        $this->assertSame([10], $sitesDb->waited);
        $this->assertSame(['CREATE DATABASE `shop_new`', 'DROP DATABASE IF EXISTS `shop_new`'], $sitesDb->ran);
        $this->assertSame('shop_old', $row->fresh()?->database);
        $this->assertSame([
            ['revokeIfExists', 'shop_user', 'shop_new'],
            ['updatePrivileges', 'shop_user', 'shop_old', 'ALL PRIVILEGES'],
        ], $mysql->recorded());
    }

    private function mysqlOn(LockedTableSitesDb $sitesDb): RecordingMysql
    {
        return new class($sitesDb) extends RecordingMysql
        {
            public function __construct(private readonly LockedTableSitesDb $sitesDb)
            {
                parent::__construct();
            }

            public function databases(): Databases
            {
                return new class($this->sitesDb) extends Databases
                {
                    public function databaseExists(string $name): bool
                    {
                        return false;
                    }

                    public function tables(string $name): array
                    {
                        return ['posts'];
                    }

                    public function hasObjectsBeyondTables(string $name): bool
                    {
                        return false;
                    }
                };
            }
        };
    }
}
