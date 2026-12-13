<?php

namespace Tests\Integration\Project;

use App\Exceptions\ProblemException;
use App\Jobs\CopyProject;
use App\Lib\Domains\CopyDomain;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectRebuild;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * POST /projects/{name}/clone copies in the request and holds a task while it does, so a delete of the source or the
 * copy, and a backup or rebuild of the half-made copy, are refused mid-copy.
 */
class CloneAsCopyTaskTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Queue::fake();
        LocalRoot::answerLocally();
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_runs_as_the_copys_task_that_names_its_source_until_it_is_done(): void
    {
        $source = $this->source();
        $seen = [];
        $copier = new class(static function (User $copy) use (&$seen): void {
            $task = ProjectRebuild::pendingTask($copy->username);
            $seen = [
                'copy' => $task === null ? null : [$task->job_type, $task->status, $task->details['from'] ?? null],
                'source_read' => Task::query()
                    ->where('job_type', CopyProject::class)
                    ->where('details->from', 'shop')
                    ->whereNotIn('status', Task::TERMINAL_STATUSES)
                    ->exists(),
            ];
        }) extends ProjectCopier {
            public function __construct(private \Closure $during) {}

            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                ($this->during)($copy);

                return [];
            }
        };

        [$copy] = $copier->cloneNow($source, 'shopcopy', null, true);

        // What the delete of either project and the deploy-lock checks of the copy read while the files are copied.
        $this->assertSame([CopyProject::class, Task::STATUS_RUNNING, 'shop'], $seen['copy'] ?? null);
        $this->assertTrue($seen['source_read'] ?? false);
        $this->assertSame('shopcopy', $copy->username);
        $this->assertSame(Task::STATUS_COMPLETED, Task::query()->where('username', 'shopcopy')->sole()->status);
        $this->assertNull(ProjectRebuild::pendingTask('shopcopy'));
    }

    /** The rollback of a failed copy failing left a project on the engine, with nothing in the engine's log. */
    public function test_a_failed_copy_its_rollback_cannot_remove_is_logged(): void
    {
        $source = $this->source();
        $copy = $source->makeClone('shopcopy', CopyDomain::forClone($source->domain, null));
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('destroy')->andThrow(new RuntimeException('Refusing hostname for a root command'));
        $system = Mockery::mock(System::class);
        $system->shouldReceive('project')->andReturn($project);
        $this->app->instance(System::class, $system);
        Log::spy();
        $copier = new class extends ProjectCopier {
            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                throw new RuntimeException('Failed to move the copy\'s site');
            }
        };

        try {
            $copier->copy($source, $copy, true);
            $this->fail('The failed copy was answered as a success.');
        } catch (ProblemException) {
        }

        Log::shouldHaveReceived('error')
            ->withArgs(static fn (string $message): bool => str_contains($message, 'shopcopy') && str_contains($message, 'Refusing hostname'))
            ->once();
        Log::shouldHaveReceived('warning')
            ->withArgs(static fn (string $message): bool => str_contains($message, 'Failed to move the copy'))
            ->once();
    }

    private function source(): User
    {
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');

        return $source->refresh();
    }
}
