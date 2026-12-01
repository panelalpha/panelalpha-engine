<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CopyProject;
use App\Jobs\DeployProject;
use App\Jobs\FillProject;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Host\ApiFeatures;
use App\Lib\Project\ProjectRebuild;
use App\Models\PgsqlDatabase;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\System\Project\EmptyTarget;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * PUT /projects/{username}/source with a `project` source: an empty project filled with a copy of another, refused
 * with the field as sent when either project cannot take part.
 */
class ProjectSourceFillHttpTest extends TestCase
{
    use InMemoryDatabase;

    private bool $docrootsEmpty = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild
        {
            protected function lockQueue(DeployLogPaths $paths)
            {
                return fopen('php://memory', 'r');
            }
        });
        $this->app->instance(EmptyTarget::class, new EmptyTarget(fn (): bool => $this->docrootsEmpty));
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_empty_php_hosting_project_is_filled_from_a_suspended_template(): void
    {
        $template = $this->classic('tpl');
        $template->status = 'suspended';
        $template->save();
        $this->classic('shop');

        $response = $this->fill('shop', ['from' => 'tpl']);

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.action', 'attach_copy');
        $response->assertJsonPath('data.details.source_type', 'project');
        $response->assertJsonPath('data.details.from', 'tpl');
        $response->assertJsonPath('data.details.copy_databases', true);
        $this->assertSame(['type' => 'project', 'from' => 'tpl'], User::findByUsername('shop')?->getDetails()['source'] ?? null);
        $this->assertSame('suspended', User::findByUsername('tpl')?->status);
        Queue::assertPushed(FillProject::class, static fn (FillProject $job): bool => $job->fromUsername === 'tpl'
            && $job->toUsername === 'shop'
            && $job->copyDatabases);
    }

    public function test_an_empty_container_project_is_filled_from_another_container_project(): void
    {
        $this->container('apptpl');
        $this->container('app');

        $response = $this->fill('app', ['from' => 'apptpl', 'copy_databases' => false]);

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.copy_databases', false);
        Queue::assertPushed(FillProject::class, static fn (FillProject $job): bool => ! $job->copyDatabases);
    }

    /** A fill copies MySQL databases only; the source's PostgreSQL ones would be left behind. */
    public function test_a_source_with_postgresql_databases_fills_only_without_its_databases(): void
    {
        $template = $this->classic('tpl');
        PgsqlDatabase::create(['user_id' => $template->id, 'database' => 'tpl_app']);
        $this->classic('shop');

        $this->assertRefused($this->fill('shop', ['from' => 'tpl']), 422, 'source.copy_databases', 'copy_pgsql_unsupported');
        $this->assertNull(User::findByUsername('shop')?->getDetails()['source'] ?? null);

        $this->fill('shop', ['from' => 'tpl', 'copy_databases' => false])->assertStatus(202);
        Queue::assertPushed(FillProject::class, static fn (FillProject $job): bool => ! $job->copyDatabases);
    }

    public function test_a_project_that_already_holds_a_site_is_refused(): void
    {
        $this->classic('tpl');
        $this->classic('busy');
        $this->docrootsEmpty = false;

        $this->assertRefused($this->fill('busy', ['from' => 'tpl']), 409, 'source.type', 'project_not_empty');
    }

    public function test_a_container_project_that_already_runs_an_application_is_refused(): void
    {
        $this->container('apptpl');
        $this->container('ran', ['deployment_status' => 'success']);
        $this->container('hasgit', ['git_repo' => 'https://github.com/acme/shop']);

        $this->assertRefused($this->fill('ran', ['from' => 'apptpl']), 409, 'source.type', 'project_not_empty');
        $this->assertRefused($this->fill('hasgit', ['from' => 'apptpl']), 409, 'source.type', 'project_not_empty');
    }

    public function test_the_source_must_exist_be_another_project_and_be_of_the_same_kind(): void
    {
        $this->classic('shop');
        $this->container('apptpl');

        $this->assertRefused($this->fill('shop', ['from' => 'nobody']), 422, 'source.from', 'source_project_not_found');
        $this->assertRefused($this->fill('shop', ['from' => 'shop']), 422, 'source.from', 'source_is_target');
        $this->assertRefused($this->fill('shop', ['from' => 'apptpl']), 422, 'source.from', 'source_kind_mismatch');
        $this->assertRefused($this->fill('shop', []), 422, 'source.from', 'source_from_required');
    }

    public function test_a_copied_database_name_that_is_taken_is_refused(): void
    {
        $template = $this->classic('tpl');
        $template->mysqlDatabases()->create(['database' => 'tpl_wp']);
        $shop = $this->classic('shop');
        $other = $this->classic('other');
        $other->mysqlDatabases()->create(['database' => 'shop_wp']);

        $this->assertRefused($this->fill('shop', ['from' => 'tpl']), 409, 'source.copy_databases', 'database_exists');
        $this->assertNull($shop->refresh()->getDetails()['source'] ?? null);
    }

    public function test_a_busy_target_is_refused_with_the_task_that_holds_it(): void
    {
        $this->classic('tpl');
        $this->classic('shop');
        $deploy = Task::start(jobType: DeployProject::class, queue: 'default', username: 'shop', details: []);

        $response = $this->fill('shop', ['from' => 'tpl']);

        $response->assertStatus(409);
        $response->assertJsonPath('task_id', $deploy->id);
        Queue::assertNothingPushed();
    }

    public function test_a_source_being_copied_is_refused(): void
    {
        $this->classic('tpl');
        $this->classic('shop');
        $this->classic('first');
        Task::start(jobType: CopyProject::class, queue: 'default', username: 'first', details: ['from' => 'tpl']);

        $this->fill('shop', ['from' => 'tpl'])->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_build_is_not_sent_with_a_project_source(): void
    {
        $this->classic('tpl');
        $this->classic('shop');

        $response = $this->putJson('/api/projects/shop/source', [
            'source' => ['type' => 'project', 'from' => 'tpl'],
            'build' => ['recipe' => 'php'],
        ]);

        $this->assertRefused($response, 422, 'build', 'field_not_allowed');
    }

    public function test_the_engine_says_it_fills_from_a_project(): void
    {
        $this->assertContains('project_source_attach_copy', ApiFeatures::ALL);
    }

    /** @param  array<string, mixed>  $source */
    private function fill(string $username, array $source): TestResponse
    {
        return $this->putJson("/api/projects/{$username}/source", ['source' => ['type' => 'project', ...$source]]);
    }

    private function assertRefused(TestResponse $response, int $status, string $field, string $code): void
    {
        $response->assertStatus($status);
        $response->assertJsonPath('problems.0.field', $field);
        $response->assertJsonPath('problems.0.code', $code);
        Queue::assertNotPushed(FillProject::class);
    }

    private function classic(string $username): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        $this->makeMainDomain($user, $user->domain);

        return $user;
    }

    /** @param  array<string, mixed>  $details */
    private function container(string $username, array $details = []): User
    {
        $user = $this->makeUser($username, ['template' => 'dind', ...$details]);
        $this->makeMainDomain($user, $user->domain);

        return $user;
    }
}
