<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Lib\Project\ProjectIdle;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A database import, export or rename checks that the project is idle and queues its task in one step: two exports
 * sent together both passed the check before either had queued, both answered 202, and the second task failed on
 * the lock the first held.
 */
class MysqlDatabaseJobOneAtATimeHttpTest extends TestCase
{
    use InMemoryDatabase;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        config(['projects.queue_lock_wait_seconds' => 0]);
        $this->app->instance(System::class, new class extends System
        {
            public function __construct() {}

            public function projectHomeDirPath(string $username): string
            {
                return '/home/'.$username;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $action = is_array($cmd) ? LocalRoot::action($cmd) : null;
                if ($action === 'account.resolvedFile') {
                    $values = LocalRoot::values($cmd);

                    return FakeProcess::ok(end($values)."\n");
                }

                return FakeProcess::ok();
            }
        });
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_', 'UID' => 1001, 'GID' => 1001]);
        $this->shop->mysqlDatabases()->create(['database' => 'shop_db']);
    }

    /** @return iterable<string, array{0: string, 1: array<string, string>}> */
    public static function jobs(): iterable
    {
        yield 'an export' => ['export', []];
        yield 'an import' => ['import', ['file' => 'dump.sql']];
        yield 'a rename' => ['rename', ['name' => 'shop_new']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jobs')]
    public function test_a_job_sent_while_another_is_being_queued_is_refused_and_queues_nothing(string $job, array $body): void
    {
        $other = Cache::lock(ProjectIdle::lockKey($this->shop), 60);
        $this->assertTrue($other->get());

        $this->send($job, $body)
            ->assertStatus(409)
            ->assertJsonPath('code', 'project_busy');

        $this->assertSame(0, Task::query()->count());
        $other->release();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jobs')]
    public function test_the_second_of_two_jobs_finds_the_first_queued(string $job, array $body): void
    {
        $this->send($job, $body)->assertStatus(202);

        $this->send($job, $body)->assertStatus(409);

        $this->assertSame(1, Task::query()->count());
    }

    /** @param array<string, string> $body */
    private function send(string $job, array $body): \Illuminate\Testing\TestResponse
    {
        return $job === 'rename'
            ? $this->putJson('/api/projects/shop/mysql/databases/shop_db/rename', $body)
            : $this->postJson("/api/projects/shop/mysql/databases/shop_db/{$job}", $body);
    }
}
