<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Project\ProjectCopier;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\CopiesNothing;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * Only a fill checked the MySQL names a copy's databases and users would take: a clone or staging copy provisioned the
 * account first and failed on the SQL server with its raw error. A taken name is refused before anything is made.
 */
class CopyDatabaseNameTakenTest extends TestCase
{
    use InMemoryDatabase;

    private User $source;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        // The copying itself is not what is tested: a clone the checks let through stops here.
        $this->app->instance(ProjectCopier::class, new class extends ProjectCopier
        {
            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                return [];
            }
        });
        // One name each: a name no row holds is asked of the SQL server, which a test does not have.
        $this->source = $this->makeUser('shop', ['template' => 'default', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($this->source, 'shop.example.test');
        $this->other = $this->makeUser('other', ['template' => 'default', 'mysql_prefix' => 'other_'], 'other.example.test');
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_whose_database_name_is_taken_is_refused_before_it_is_made(): void
    {
        $this->source->mysqlDatabases()->create(['database' => 'shop_data']);
        MysqlDatabase::create(['user_id' => $this->other->id, 'database' => 'dbl_data']);

        $this->assertRefused($this->postJson('/api/projects/shop/clone', ['new_username' => 'dbl']), "database would be named 'dbl_data'");
    }

    public function test_a_staging_copy_whose_database_user_name_is_taken_is_refused_before_it_is_made(): void
    {
        $this->source->mysqlUsers()->create(['user' => 'shop_u1']);
        MysqlUser::create(['user_id' => $this->other->id, 'user' => 'dbl_u1']);

        $this->assertRefused($this->postJson('/api/projects/shop/staging', ['new_username' => 'dbl']), "database user would be named 'dbl_u1'");
    }

    public function test_the_staging_command_refuses_it_too(): void
    {
        $this->source->mysqlDatabases()->create(['database' => 'shop_data']);
        MysqlDatabase::create(['user_id' => $this->other->id, 'database' => 'dbl_data']);
        $this->app->instance(System::class, CopiesNothing::system());

        $this->artisan('project:staging', ['project' => 'shop', '--new-username' => 'dbl', '--domain' => 'dbl.example.test'])
            ->expectsOutputToContain("database would be named 'dbl_data', which already exists")
            ->assertExitCode(1);

        $this->assertNull(User::findByUsername('dbl'));
    }

    public function test_a_copy_without_its_databases_does_not_need_the_names(): void
    {
        $this->source->mysqlDatabases()->create(['database' => 'shop_data']);
        MysqlDatabase::create(['user_id' => $this->other->id, 'database' => 'dbl_data']);

        $this->postJson('/api/projects/shop/staging', ['new_username' => 'dbl', 'copy_databases' => false])->assertStatus(202);
    }

    private function assertRefused(TestResponse $response, string $named): void
    {
        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'new_username');
        $response->assertJsonPath('problems.0.code', 'database_exists');
        $this->assertStringContainsString($named, (string) $response->json('problems.0.message'));
        $this->assertNull(User::findByUsername('dbl'));
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }
}
