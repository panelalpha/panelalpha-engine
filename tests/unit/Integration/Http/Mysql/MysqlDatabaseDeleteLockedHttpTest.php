<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlDatabase;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\SsoAccount;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LockedTableSitesDb;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A database delete while another connection keeps one of its tables locked. Left to the server's own wait, the drop
 * outlived the panel's half-minute timeout, the client was told the delete failed, and the database went once the
 * lock was released.
 */
class MysqlDatabaseDeleteLockedHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** How long the panel waits for the engine's answer. */
    private const CALLER_TIMEOUT_SECONDS = 30;

    private User $shop;

    private RecordingMysql $mysql;

    private LockedTableSitesDb $sitesDb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_one']);

        $this->sitesDb = new LockedTableSitesDb('shop_lockdb');
        $this->mysql = new class($this->sitesDb) extends RecordingMysql
        {
            public function __construct(private readonly LockedTableSitesDb $sitesDb)
            {
                parent::__construct();
            }

            public function databases(): Databases
            {
                return new Databases($this->sitesDb);
            }
        };
        $mysql = $this->mysql;
        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->app->instance(SiteDatabase::class, new class extends SiteDatabase
        {
            public function nameOf(User $user): ?string
            {
                return null;
            }

            public function userOf(User $user): ?string
            {
                return null;
            }
        });
    }

    public function test_a_delete_behind_a_table_lock_is_refused_in_time_and_the_database_is_not_dropped_later(): void
    {
        $this->shop->mysqlDatabases()->create(['database' => 'shop_lockdb']);

        $this->deleteJson('/api/projects/shop/mysql/databases/lockdb')
            ->assertStatus(409)
            ->assertJsonPath('code', 'mysql_database_in_use');

        $this->assertSame([], $this->sitesDb->ranOnceTheLockWasReleased, 'the drop was left waiting and ran once the lock was released');
        $this->assertCount(1, $this->sitesDb->waited);
        $this->assertLessThan(self::CALLER_TIMEOUT_SECONDS, $this->sitesDb->waited[0]);
        $this->assertTrue(MysqlDatabase::query()->where('database', 'shop_lockdb')->exists());
        $this->assertSame([], $this->mysql->recorded(), 'the users keep their grants on a database that stays');
    }

    public function test_a_delete_with_no_lock_in_the_way_drops_the_database_at_once(): void
    {
        $this->shop->mysqlDatabases()->create(['database' => 'shop_free']);

        $this->deleteJson('/api/projects/shop/mysql/databases/free')->assertOk();

        $this->assertSame(['SET STATEMENT lock_wait_timeout=10 FOR DROP DATABASE IF EXISTS `shop_free`'], $this->sitesDb->ran);
        $this->assertSame([
            ['revokeAllOnDatabase', 'shop_one', 'shop_free'],
            ['revokeAllOnDatabase', SsoAccount::nameFor($this->shop), 'shop_free'],
        ], $this->mysql->recorded());
        $this->assertFalse(MysqlDatabase::query()->where('database', 'shop_free')->exists());
    }
}
