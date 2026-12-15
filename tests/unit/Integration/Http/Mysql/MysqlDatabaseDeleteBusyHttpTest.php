<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Jobs\RestoreBackup;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * DELETE /projects/{username}/mysql/databases/{dbname} while a restore of the project runs is a 409, as a rename of
 * the same database is.
 */
class MysqlDatabaseDeleteBusyHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->mysql = new RecordingMysql;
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
        });
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlDatabases()->create(['database' => 'shop_race']);
    }

    public function test_a_delete_while_a_restore_runs_is_refused_and_the_database_kept(): void
    {
        Task::start(jobType: RestoreBackup::class, queue: 'default', username: 'shop')->markRunning();

        $this->deleteJson('/api/projects/shop/mysql/databases/race')->assertStatus(409);

        $this->assertSame([], $this->mysql->recorded());
        $this->assertTrue(MysqlDatabase::query()->where('database', 'shop_race')->exists());
    }

    public function test_a_delete_of_an_idle_project_goes_through(): void
    {
        $this->deleteJson('/api/projects/shop/mysql/databases/race')->assertOk();

        $this->assertSame([['deleteDatabase', 'shop_race'], ['revokeAllOnDatabase', 'sso_shop', 'shop_race']], $this->mysql->recorded());
    }
}
