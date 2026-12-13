<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\ExportMysqlDatabase;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * POST /projects/{username}/mysql/databases/{dbname}/export validates the table
 * up front, refuses a busy project, and queues the export with a task whose
 * details name the database it dumps.
 */
class MysqlDatabaseExportHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    public function test_an_export_is_queued_with_its_task(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');

        $response = $this->postJson('/api/projects/shop/mysql/databases/shop_wp/export');

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.action', 'mysql_database_export');
        $response->assertJsonPath('data.details.database', 'shop_wp');
        $response->assertJsonPath('data.details.table', null);
        Queue::assertPushed(
            ExportMysqlDatabase::class,
            static fn (ExportMysqlDatabase $job): bool => $job->username === 'shop'
                && $job->database === 'shop_wp'
                && $job->table === null,
        );
    }

    public function test_a_database_named_without_the_prefix_exports_the_prefixed_one(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');

        $this->postJson('/api/projects/shop/mysql/databases/wp/export')
            ->assertStatus(202)
            ->assertJsonPath('data.details.database', 'shop_wp');
    }

    public function test_one_table_can_be_exported_alone(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');

        $this->postJson('/api/projects/shop/mysql/databases/shop_wp/export', ['table' => 'wp_posts'])
            ->assertStatus(202)
            ->assertJsonPath('data.details.table', 'wp_posts');
        Queue::assertPushed(
            ExportMysqlDatabase::class,
            static fn (ExportMysqlDatabase $job): bool => $job->table === 'wp_posts',
        );
    }

    public function test_a_table_name_outside_the_grammar_is_refused(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');

        foreach (['wp_posts; DROP DATABASE shop_wp', "wp_posts\nwp_users"] as $table) {
            $this->postJson('/api/projects/shop/mysql/databases/shop_wp/export', ['table' => $table])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'table');
        }

        Queue::assertNothingPushed();
    }

    /** A blank name arrived as null and dumped every table, while the task said no table had been asked for. */
    public function test_a_table_that_names_nothing_is_refused_instead_of_dumping_every_table(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');

        foreach (['', ' ', null] as $table) {
            $this->postJson('/api/projects/shop/mysql/databases/shop_wp/export', ['table' => $table])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'table');
        }

        Queue::assertNothingPushed();
    }

    public function test_a_project_busy_with_another_job_is_refused(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');
        Task::start(jobType: 'App\\Jobs\\RebuildProject', queue: 'default', username: 'shop')
            ->markRunning();

        $this->postJson('/api/projects/shop/mysql/databases/shop_wp/export')->assertStatus(409);

        Queue::assertNothingPushed();
    }

    public function test_an_unknown_database_is_not_found(): void
    {
        $this->projectWithDatabase('shop', 'shop_wp');

        $this->postJson('/api/projects/shop/mysql/databases/shop_missing/export')->assertStatus(404);

        Queue::assertNothingPushed();
    }

    public function test_an_unknown_project_is_not_found(): void
    {
        $this->postJson('/api/projects/nobody/mysql/databases/shop_wp/export')->assertStatus(404);
    }

    private function projectWithDatabase(string $username, string $database): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        $user->mysqlDatabases()->create(['database' => $database]);

        return $user->refresh();
    }
}
