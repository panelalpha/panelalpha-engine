<?php

namespace Tests\Integration\Deploy;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A create's deploy cancelled after its worker took the task but before it opened its deploy log answered "No
 * running or queued deploy to cancel" while the project installed. The cancel lands on the task, and the job stops
 * once its log is open, before it sets anything up.
 */
class DeployCancelStartingTest extends TestCase
{
    use InMemoryDatabase;

    private string $username;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->username = 'scancel' . bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        DeployLogger::stopStreaming();
        DeployLogger::deleteUserLogs($this->username);
        foreach (['tasks', 'domains', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    private function runningCreate(): Task
    {
        $task = Task::start(DeployProject::class, 'default', $this->username);
        $task->markRunning();

        return $task->refresh();
    }

    public function test_a_create_whose_log_is_not_open_yet_is_cancelled_by_its_task(): void
    {
        $this->makeUser($this->username, ['template' => 'dind', 'git_repo' => 'https://github.com/octocat/Hello-World.git']);
        $task = $this->runningCreate();

        $this->postJson("/api/projects/{$this->username}/deploy-cancel")
            ->assertOk()
            ->assertExactJson(['data' => ['cancelled' => true, 'task_id' => $task->id]]);

        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
    }

    public function test_a_running_rebuild_without_its_log_is_still_nothing_to_cancel(): void
    {
        $this->makeUser($this->username, ['template' => 'dind']);
        $task = Task::start(RebuildProject::class, 'default', $this->username);
        $task->markRunning();

        $this->postJson("/api/projects/{$this->username}/deploy-cancel")
            ->assertStatus(409)
            ->assertExactJson(['message' => 'No running or queued deploy to cancel']);

        $this->assertSame(Task::STATUS_RUNNING, $task->refresh()->status);
    }

    public function test_the_job_stops_once_its_log_is_open_when_its_task_was_cancelled_meanwhile(): void
    {
        $user = $this->makeUser($this->username, ['template' => 'dind', 'git_repo' => 'https://github.com/octocat/Hello-World.git']);
        $task = Task::start(DeployProject::class, 'default', $this->username);
        $job = new class ($user->username, (int) $user->id) extends DeployProject {
            public bool $deployed = false;

            public bool $forgotten = false;

            private bool $checked = false;

            public function __construct(string $username, int $userId)
            {
                parent::__construct($username, userId: $userId);
            }

            /** The cancel lands right after the worker checked the task it took. */
            public function isCancelled(): bool
            {
                if (! $this->checked) {
                    $this->checked = true;
                    $this->task()?->markCancelled();

                    return false;
                }

                return parent::isCancelled();
            }

            protected function runDeployment(User $user, ?DeployLogger $logger, callable $keepTail): void
            {
                $this->deployed = true;
            }

            protected function forgetProjectNeverSetUp(Task $task): void
            {
                $this->forgotten = true;
            }
        };

        $job->attachTask($task)->handle();

        $this->assertFalse($job->deployed, 'the cancelled create set nothing up');
        $this->assertTrue($job->forgotten, 'the project it never set up is forgotten, as a create withdrawn from the queue is');
        $this->assertSame(Task::STATUS_CANCELLED, $task->refresh()->status);
    }
}
