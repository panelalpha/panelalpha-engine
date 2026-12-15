<?php

namespace Tests\Integration\Deploy;

use App\Jobs\RebuildProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Project\ProjectRebuild;
use App\Models\Task;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A rebuild accepted in the second a PHP webserver switch started ran beside it: it copied the new webserver's
 * configuration before the switch had written it (`cp: cannot stat '.../missing/httpd_config.conf'`) and the task was
 * lost. The job waits for the switch before it opens the deploy log, and only then deploys, on the new webserver.
 */
class RebuildProjectDuringWebserverSwitchTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $events = &$this->events;
        $this->app->instance(ProjectRebuild::class, new class ($events) extends ProjectRebuild {
            /** @param list<string> $events */
            public function __construct(private array &$events)
            {
            }

            public function openLog(User $user, string $action): ?DeployLogger
            {
                $this->events[] = 'open-log';

                return null;
            }

            public function run(User $user, string $action, ?DeployLogger $logger, ?string $zipPath, array $git = [], ?\App\Lib\Upload\ArchiveSource $archive = null, \App\Lib\Deploy\Source\ArchiveImportMode $mode = \App\Lib\Deploy\Source\ArchiveImportMode::Replace): array
            {
                $this->events[] = 'run';

                return [];
            }
        });
    }

    protected function tearDown(): void
    {
        DeployLogger::stopStreaming();
        app(DeployPlanContext::class)->clear();
        app(RecipeChoiceContext::class)->clear();
        parent::tearDown();
    }

    public function test_a_rebuild_queued_as_a_switch_starts_waits_for_it_and_then_deploys(): void
    {
        $user = $this->makeUser('rs' . bin2hex(random_bytes(4)), ['template' => 'php']);

        $task = $this->runJob($this->job($user->username, switchChecks: 3), $user);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertSame(['switch-running', 'pause', 'switch-running', 'pause', 'switch-running', 'pause', 'switch-over', 'open-log', 'run'], $this->events);
    }

    public function test_a_switch_that_outlasts_the_wait_fails_the_task_by_name_without_deploying(): void
    {
        $user = $this->makeUser('rs' . bin2hex(random_bytes(4)), ['template' => 'php']);

        $task = $this->runJob($this->job($user->username, switchChecks: PHP_INT_MAX), $user);

        $this->assertSame(Task::STATUS_FAILED, $task->status);
        $this->assertSame('webserver_switching', $task->details['problems'][0]['code'] ?? null);
        $this->assertNotContains('open-log', $this->events);
        $this->assertNotContains('run', $this->events);
    }

    public function test_without_a_switch_it_deploys_at_once(): void
    {
        $user = $this->makeUser('rs' . bin2hex(random_bytes(4)), ['template' => 'php']);

        $task = $this->runJob($this->job($user->username, switchChecks: 0), $user);

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertNotContains('pause', $this->events);
        $this->assertSame(['open-log', 'run'], array_values(array_diff($this->events, ['switch-over'])));
    }

    /** A job that sees the switch running for its first $switchChecks looks, and records each look and pause. */
    private function job(string $username, int $switchChecks): RebuildProject
    {
        $events = &$this->events;

        return new class ($username, $switchChecks, $events) extends RebuildProject {
            /** @param list<string> $events */
            public function __construct(string $username, private int $switchChecks, private array &$events)
            {
                parent::__construct($username);
            }

            protected function webserverSwitchRunning(): bool
            {
                if ($this->switchChecks > 0) {
                    $this->switchChecks--;
                    $this->events[] = 'switch-running';

                    return true;
                }
                $this->events[] = 'switch-over';

                return false;
            }

            protected function pauseForWebserverSwitch(int $seconds): void
            {
                $this->events[] = 'pause';
            }
        };
    }

    private function runJob(RebuildProject $job, User $user): Task
    {
        $task = Task::start(jobType: RebuildProject::class, queue: 'default', username: $user->username, details: [
            'username' => $user->username,
            'action' => ProjectRebuild::REBUILD,
        ]);
        $job->attachTask($task);
        try {
            $this->app->call([$job, 'handle']);
        } catch (\Throwable) {
            // runTask() has recorded it on the task, which is what is asserted.
        }

        return $task->refresh();
    }
}
