<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Jobs\RenameMysqlDatabase;
use App\Lib\Project\ProjectIdle;
use App\Models\MysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * A privilege save or revoke racing a delete or rename of its database: MariaDB keeps a grant on a dropped name, so a
 * grant saved after the delete or rename read the grants stayed on the old name, writes through it were lost, and a
 * database created again under that name inherited it.
 */
class MysqlGrantRacesHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['projects.queue_lock_wait_seconds' => 0]);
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
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_ren1']);
        $this->shop->mysqlUsers()->create(['user' => 'shop_u2']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function changes(): iterable
    {
        yield 'a save' => ['save'];
        yield 'a revoke' => ['revoke'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function test_a_grant_change_while_a_rename_of_the_projects_database_is_queued_or_running_is_refused(string $change): void
    {
        $rename = Task::start(
            jobType: RenameMysqlDatabase::class,
            queue: 'default',
            username: 'shop',
            details: ['action' => 'mysql_database_rename', 'from' => 'shop_ren1', 'to' => 'shop_ren2'],
        );

        foreach ([Task::STATUS_QUEUED, Task::STATUS_RUNNING] as $status) {
            $rename->forceFill(['status' => $status])->save();

            $response = $this->change($change)->assertStatus(409);
            $this->assertStringStartsWith('project_busy', (string) $response->json('code'));
            $this->assertStringContainsString('database rename', (string) $response->json('message'));
        }

        $this->assertSame([], $this->mysql->recorded());
    }

    /** A database delete drops the database and revokes its grants holding the project's job lock. */
    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function test_a_grant_change_while_the_projects_job_lock_is_held_is_refused(string $change): void
    {
        $deleting = Cache::lock(ProjectIdle::lockKey($this->shop), 60);
        $this->assertTrue($deleting->get());

        $this->change($change)->assertStatus(409)->assertJsonPath('code', 'project_busy');

        $deleting->release();
        $this->assertSame([], $this->mysql->recorded());
    }

    /** The delete finished between the request's lookup and its grant: the grant is not left on the dropped name. */
    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function test_a_grant_change_on_a_database_deleted_after_it_was_looked_up_is_not_found(string $change): void
    {
        $this->afterTheLookup(static fn (MysqlDatabase $row) => MysqlDatabase::query()->whereKey($row->getKey())->delete());

        $this->change($change)->assertNotFound();

        $this->assertSame([], $this->mysql->recorded());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function test_a_grant_change_on_a_database_renamed_after_it_was_looked_up_is_not_found(string $change): void
    {
        $this->afterTheLookup(static fn (MysqlDatabase $row) => MysqlDatabase::query()->whereKey($row->getKey())->update(['database' => 'shop_ren2']));

        $this->change($change)->assertNotFound();

        $this->assertSame([], $this->mysql->recorded());
    }

    public function test_a_grant_change_of_an_idle_project_goes_through(): void
    {
        $this->change('save')->assertOk();
        $this->change('revoke')->assertOk();

        $this->assertSame([
            ['updatePrivileges', 'shop_u2', 'shop_ren1', 'ALL PRIVILEGES'],
            ['revokeAllOnDatabase', 'shop_u2', 'shop_ren1'],
        ], $this->mysql->recorded());
    }

    /** @param  callable(MysqlDatabase): mixed  $meanwhile  run once, right after the request read the database's row */
    private function afterTheLookup(callable $meanwhile): void
    {
        $done = false;
        MysqlDatabase::retrieved(static function (MysqlDatabase $row) use (&$done, $meanwhile): void {
            if (! $done) {
                $done = true;
                $meanwhile($row);
            }
        });
    }

    private function change(string $change): \Illuminate\Testing\TestResponse
    {
        return $change === 'save'
            ? $this->putJson('/api/projects/shop/mysql/privileges/u2/ren1', ['privileges' => 'ALL PRIVILEGES'])
            : $this->deleteJson('/api/projects/shop/mysql/privileges/u2/ren1');
    }
}
