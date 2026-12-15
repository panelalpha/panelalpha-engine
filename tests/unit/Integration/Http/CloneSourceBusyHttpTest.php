<?php

namespace Tests\Integration\Http;

use App\Exceptions\DeployBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\CopyProject;
use App\Jobs\RebuildProject;
use App\Jobs\RestoreBackup;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Project\ProjectCopier;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A copy of a project read while a restore or deploy replaces its tree would carry a half-replaced home, so it is
 * refused with the 409 a staging copy or a rebuild of that project answers.
 */
class CloneSourceBusyHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        $this->app->instance(ProjectCopier::class, new class extends ProjectCopier
        {
            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                return [];
            }
        });
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs('shop');
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_during_a_restore_of_its_source_is_a_409_naming_the_restore(): void
    {
        $restore = $this->running(RestoreBackup::class);

        $response = $this->postJson('/api/projects/shop/clone', ['new_username' => 'shopcopy']);

        $response->assertStatus(409);
        $this->assertStringContainsString("restore task {$restore->id}", (string) $response->json('message'));
        $this->assertNothingCopied();
    }

    public function test_a_clone_during_a_rebuild_of_its_source_is_a_409_naming_the_rebuild(): void
    {
        $rebuild = $this->running(RebuildProject::class);

        $response = $this->postJson('/api/projects/shop/clone', ['new_username' => 'shopcopy', 'copy_databases' => true]);

        $response->assertStatus(409);
        $response->assertJsonPath('code', DeployBusyException::TASK);
        $response->assertJsonPath('task_id', $rebuild->id);
        $this->assertNothingCopied();
    }

    public function test_a_typed_copy_during_a_restore_of_its_source_is_a_409_naming_the_restore(): void
    {
        $restore = $this->running(RestoreBackup::class);

        $response = $this->typedCopy();

        $response->assertStatus(409);
        $this->assertStringContainsString("restore task {$restore->id}", (string) $response->json('message'));
        $this->assertNothingCopied();
        Queue::assertNotPushed(CopyProject::class);
    }

    public function test_a_source_whose_restore_has_finished_is_cloned(): void
    {
        $this->running(RestoreBackup::class)->markCompleted();

        $this->postJson('/api/projects/shop/clone', ['new_username' => 'shopcopy'])->assertStatus(201);

        $this->assertNotNull(User::findByUsername('shopcopy'));
    }

    public function test_a_source_whose_rebuild_has_failed_gets_a_typed_copy(): void
    {
        $this->running(RebuildProject::class)->markFailed('earlier');

        $this->typedCopy()->assertStatus(202);

        Queue::assertPushed(CopyProject::class);
    }

    /** @param class-string $jobType */
    private function running(string $jobType): Task
    {
        $task = Task::start(jobType: $jobType, queue: 'default', username: 'shop');
        $task->markRunning('job-1');

        return $task;
    }

    private function typedCopy(): TestResponse
    {
        return $this->postJson('/api/projects', [
            'name' => 'shopcopy',
            'domain' => ['name' => 'copy.example.test'],
            'source' => ['type' => 'project', 'from' => 'shop'],
        ]);
    }

    private function assertNothingCopied(): void
    {
        $this->assertSame(['shop'], User::query()->pluck('username')->all());
        $this->assertFalse(Task::query()->where('job_type', CopyProject::class)->exists());
    }
}
