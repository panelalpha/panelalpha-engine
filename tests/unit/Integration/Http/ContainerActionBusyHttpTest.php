<?php

namespace Tests\Integration\Http;

use App\Exceptions\DeployBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\RebuildProject;
use App\Jobs\RestoreBackup;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Task;
use App\System;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A compose action asked for while a deploy replaces ~/project is refused with the 409 every other write answers,
 * instead of running compose against a tree that is half there and answering 500 with compose's own stderr.
 */
class ContainerActionBusyHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    private string $username;

    /** @var list<list<string>> every command the project's account was asked to run */
    public array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        $this->username = 'cab'.bin2hex(random_bytes(4));
        $this->tmpRoot = sys_get_temp_dir().'/pa-container-busy-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot.'/users/'.$this->username, 0777, true);
        mkdir($this->tmpRoot.'/home/'.$this->username.'/project', 0777, true);
        file_put_contents($this->tmpRoot.'/users/'.$this->username.'/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->tmpRoot.'/home/'.$this->username.'/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $test = $this;
        $this->app->instance(System::class, new class($this->tmpRoot, $test) extends System
        {
            public function __construct(private string $root, private ContainerActionBusyHttpTest $test) {}

            public function engineDirPath(): string
            {
                return $this->root;
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->ran[] = (array) $cmd;

                return '[]';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->test->ran[] = (array) $cmd;

                return FakeProcess::of(1);
            }
        });

        $this->withoutMiddleware(Authenticate::class);
        $this->makeUser($this->username, ['template' => 'dind', 'UID' => 1000, 'GID' => 1000, 'deploy_strategy' => 'compose']);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->username);
        exec('rm -rf '.escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_a_project_action_during_a_deploy_is_a_409_naming_the_deploy_and_runs_nothing(): void
    {
        $deploy = $this->runningDeploy();

        foreach (['restart', 'up', 'stop', 'down', 'pull'] as $action) {
            $response = $this->postJson("/api/projects/{$this->username}/containers/action", ['action' => $action]);

            $this->assertSame(409, $response->getStatusCode(), $action);
            $response->assertJsonPath('code', DeployBusyException::TASK);
            $response->assertJsonPath('task_id', $deploy->id);
            $this->assertStringNotContainsString($this->tmpRoot, (string) $response->getContent(), $action);
        }
        $this->assertSame([], $this->ran, 'a refused action asks the account for nothing');
    }

    public function test_a_service_action_during_a_deploy_is_a_409_naming_the_deploy_and_runs_nothing(): void
    {
        $deploy = $this->runningDeploy();

        foreach (['restart', 'start', 'stop'] as $action) {
            $response = $this->postJson("/api/projects/{$this->username}/containers/app/action", ['action' => $action]);

            $this->assertSame(409, $response->getStatusCode(), $action);
            $response->assertJsonPath('code', DeployBusyException::TASK);
            $response->assertJsonPath('task_id', $deploy->id);
        }
        $this->assertSame([], $this->ran, 'a refused action asks the account for nothing');
    }

    /**
     * A restore stops the stack and swaps ~/project: a service restarted inside it kept its bind on the tree swapped away
     * (the site served 403), or failed on the half-swapped tree and left the restore without its compose file.
     */
    public function test_a_service_action_during_a_restore_is_a_409_naming_the_restore_and_runs_nothing(): void
    {
        $restore = Task::start(jobType: RestoreBackup::class, queue: 'default', username: $this->username);
        $restore->markRunning('job-2');

        foreach (['restart', 'start', 'stop'] as $action) {
            $response = $this->postJson("/api/projects/{$this->username}/containers/app/action", ['action' => $action]);

            $this->assertSame(409, $response->getStatusCode(), $action);
            $this->assertStringContainsString("restore task {$restore->id}", (string) $response->json('message'), $action);
        }
        $this->assertSame([], $this->ran, 'a refused action asks the account for nothing');
    }

    public function test_a_finished_deploy_does_not_block_an_action(): void
    {
        $this->runningDeploy()->markFailed('earlier');

        $response = $this->postJson("/api/projects/{$this->username}/containers/action", ['action' => 'restart']);

        $this->assertNotSame(409, $response->getStatusCode());
    }

    private function runningDeploy(): Task
    {
        $task = Task::start(jobType: RebuildProject::class, queue: 'default', username: $this->username);
        $task->markRunning('job-1');

        return $task;
    }
}
