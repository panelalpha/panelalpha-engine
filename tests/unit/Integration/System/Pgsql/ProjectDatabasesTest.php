<?php

namespace Tests\Integration\System\Pgsql;

use App\Exceptions\NotFoundException;
use App\Exceptions\ProjectBusyException;
use App\Jobs\RenamePgsqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System\Services\Pgsql\DatabasesLimitReached;
use App\System\Services\Pgsql\ProjectDatabases;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The limit, the rename queue and the rename itself, without the HTTP layer
 * {@see \Tests\Unit\Http\PgsqlHttpTest} drives them through.
 */
class ProjectDatabasesTest extends TestCase
{
    use InMemoryDatabase;

    private FakePgsqlServer $server;

    private ProjectDatabases $databases;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Queue::fake();
        $this->server = new FakePgsqlServer;
        $this->databases = new ProjectDatabases($this->server->system());
        $this->shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
    }

    public function test_a_create_is_refused_only_once_the_count_meets_the_limit(): void
    {
        $this->databases->create($this->shop, 'one');

        $this->shop->setPgsqlDatabasesLimit(-1);
        $this->shop->save();
        $this->databases->create($this->shop, 'two');

        $this->shop->setPgsqlDatabasesLimit(3);
        $this->shop->save();
        $this->databases->create($this->shop, 'three');

        try {
            $this->databases->create($this->shop, 'four');
            $this->fail('the fourth database should have been refused');
        } catch (DatabasesLimitReached $e) {
            $this->assertSame(3, $e->limit);
            $this->assertSame('PostgreSQL databases limit of 3 reached.', $e->getMessage());
        }

        $this->assertArrayNotHasKey('shop_four', $this->server->databases);
        $this->assertSame([], array_filter($this->server->sql(), static fn (string $sql): bool => str_contains($sql, 'shop_four')));
    }

    public function test_a_rename_is_refused_while_the_project_is_busy(): void
    {
        $db = $this->databases->create($this->shop, 'old');
        Task::start(jobType: 'App\\Jobs\\RebuildProject', queue: 'default', username: 'shop');

        $this->expectException(ProjectBusyException::class);

        try {
            $this->databases->queueRename($this->shop, $db, 'new');
        } finally {
            Queue::assertNotPushed(RenamePgsqlDatabase::class);
        }
    }

    public function test_the_rename_refuses_a_name_taken_on_the_server_and_leaves_the_row(): void
    {
        $this->databases->create($this->shop, 'old');
        $this->server->databases['shop_new'] = true;

        try {
            $this->databases->renameByName('shop', 'shop_old', 'shop_new');
            $this->fail('the rename should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertSame("Database 'shop_new' already exists", $e->getMessage());
        }

        $this->assertSame(['shop_old'], $this->shop->pgsqlDatabases()->pluck('database')->all());
    }

    public function test_the_rename_of_a_database_the_project_no_longer_has_is_not_found(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage("PostgreSQL database 'shop_gone' not found.");

        $this->databases->renameByName('shop', 'shop_gone', 'shop_new');
    }
}
