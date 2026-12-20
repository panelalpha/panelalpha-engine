<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Jobs\RenameMysqlDatabase;
use App\Models\MysqlUser;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/** PUT /projects/{username}/mysql/users/{dbuser}/rename racing a database rename or another rename of the same user. */
class MysqlUserRenameRacesHttpTest extends TestCase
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

            public function userOf(User $user): ?string
            {
                return null;
            }
        });
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlDatabases()->create(['database' => 'shop_rr1']);
        $shop->mysqlUsers()->create(['user' => 'shop_u2']);
    }

    /**
     * The database rename moves the grants by the names it read when it started: it failed on the renamed user, and its
     * undo granted the old name, so the user lost its grant on the database.
     */
    public function test_a_user_rename_while_a_database_rename_is_queued_or_running_is_refused(): void
    {
        $rename = Task::start(
            jobType: RenameMysqlDatabase::class,
            queue: 'default',
            username: 'shop',
            details: ['action' => 'mysql_database_rename', 'from' => 'shop_rr1', 'to' => 'shop_rr2'],
        );

        foreach ([Task::STATUS_QUEUED, Task::STATUS_RUNNING] as $status) {
            $rename->forceFill(['status' => $status])->save();

            $response = $this->putJson('/api/projects/shop/mysql/users/u2/rename', ['name' => 'u2x'])->assertStatus(409);
            $this->assertStringStartsWith('project_busy', (string) $response->json('code'));
        }

        $this->assertSame([], $this->mysql->recorded());
        $this->assertSame(['shop_u2'], MysqlUser::query()->pluck('user')->all());
    }

    public function test_a_user_rename_after_the_database_rename_finished_goes_through(): void
    {
        Task::start(jobType: RenameMysqlDatabase::class, queue: 'default', username: 'shop')->markCompleted();

        $this->putJson('/api/projects/shop/mysql/users/u2/rename', ['name' => 'u2x'])->assertOk();

        $this->assertSame([['renameUser', 'shop_u2', 'shop_u2x']], $this->mysql->recorded());
    }

    /**
     * Another rename of the same user finished after this one read it: the user exists under the winner's name, so this
     * one is a 404, not a 422 telling the client to delete and recreate a user that is still there.
     */
    public function test_a_rename_of_a_user_another_rename_moved_after_it_was_looked_up_is_not_found(): void
    {
        $done = false;
        MysqlUser::retrieved(static function (MysqlUser $row) use (&$done): void {
            if (! $done) {
                $done = true;
                MysqlUser::query()->whereKey($row->getKey())->update(['user' => 'shop_ur1']);
            }
        });

        $this->putJson('/api/projects/shop/mysql/users/u2/rename', ['name' => 'ur2'])->assertNotFound();

        $this->assertSame([], $this->mysql->recorded());
        $this->assertSame(['shop_ur1'], MysqlUser::query()->pluck('user')->all());
    }
}
