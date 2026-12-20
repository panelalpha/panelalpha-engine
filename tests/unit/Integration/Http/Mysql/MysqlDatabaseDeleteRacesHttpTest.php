<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Jobs\CopyProject;
use App\Jobs\CreateStaging;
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
 * DELETE /projects/{username}/mysql/databases/{dbname} while something else reads the database: an import or rename
 * being queued, or a clone or staging copy of the project, which runs as its destination's task.
 */
class MysqlDatabaseDeleteRacesHttpTest extends TestCase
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
        });
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_db']);
    }

    /**
     * An import or rename checks the project and queues its task holding the project's job lock. A delete checked
     * outside it, answered 200 between the two, and the queued task then failed on a database that was gone.
     */
    public function test_a_delete_while_another_request_queues_a_job_of_the_project_is_refused_and_the_database_kept(): void
    {
        $queueing = Cache::lock(ProjectIdle::lockKey($this->shop), 60);
        $this->assertTrue($queueing->get());

        $this->deleteJson('/api/projects/shop/mysql/databases/db')
            ->assertStatus(409)
            ->assertJsonPath('code', 'project_busy');

        $queueing->release();
        $this->assertSame([], $this->mysql->recorded());
        $this->assertTrue(MysqlDatabase::query()->where('database', 'shop_db')->exists());
    }

    /** @return iterable<string, array{0: class-string, 1: string}> */
    public static function copies(): iterable
    {
        yield 'a clone' => [CopyProject::class, 'from'];
        yield 'a staging copy' => [CreateStaging::class, 'source'];
    }

    /**
     * The copy's task is stored under the project it creates, so the project's own idle check missed it: the clone
     * failed with "Unknown database" and the staging copy completed without the database.
     *
     * @param  class-string  $job
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('copies')]
    public function test_a_delete_while_a_copy_reads_the_project_is_refused_and_the_database_kept(string $job, string $sourceKey): void
    {
        $copy = Task::start(jobType: $job, queue: 'default', username: 'shopcopy', details: [$sourceKey => 'shop']);

        foreach ([Task::STATUS_QUEUED, Task::STATUS_RUNNING] as $status) {
            $copy->forceFill(['status' => $status])->save();

            $response = $this->deleteJson('/api/projects/shop/mysql/databases/db')->assertStatus(409);
            $this->assertStringStartsWith('project_busy', (string) $response->json('code'));
            $this->assertStringContainsString("task {$copy->id} is", (string) $response->json('message'));
        }

        $this->assertSame([], $this->mysql->recorded());
        $this->assertTrue(MysqlDatabase::query()->where('database', 'shop_db')->exists());
    }

    public function test_a_delete_after_the_copy_has_finished_goes_through(): void
    {
        Task::start(jobType: CopyProject::class, queue: 'default', username: 'shopcopy', details: ['from' => 'shop'])
            ->markCompleted();

        $this->deleteJson('/api/projects/shop/mysql/databases/db')->assertOk();

        $this->assertSame([['deleteDatabase', 'shop_db'], ['revokeAllOnDatabase', 'sso_shop', 'shop_db']], $this->mysql->recorded());
    }
}
