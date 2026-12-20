<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Backup\AppStack;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\ShellOperations;
use Tests\Support\AccountStack;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A backup or a restore stops the inner stack and starts again what it stopped, whether or not the project has a
 * recorded deploy strategy: a container project created without a source runs the engine's bootstrap compose.
 */
class AppStackTest extends TestCase
{
    /** @var list<list<string>> */
    private array $composeCommands = [];

    /** @var list<array{Id: string}> */
    private array $running = [];

    /** @var list<array{Id: string}> containers there but not running, which only `docker ps --all` lists */
    private array $stopped = [];

    private bool $stoppedOnRequest = false;

    private bool $suspended = false;

    private bool $listingFails = false;

    /** @var array<string, array<string, mixed>> the services `compose config` lists */
    private array $services = [];

    /** @var array<string, list<array{Id: string}>> each service's containers, stopped ones too */
    private array $serviceContainers = [];

    public function test_a_stack_without_a_recorded_strategy_is_started_again(): void
    {
        $this->running = [['Id' => 'app1']];
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();

        $this->assertSame([['stop'], ['start']], $this->composeCommands);
    }

    public function test_a_stack_that_ran_nothing_is_not_started(): void
    {
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();

        $this->assertSame([['stop']], $this->composeCommands);
    }

    /**
     * A core restart in the middle of a backup or a restore left the app's containers stopped: the next run stopped
     * nothing, so it started nothing again, and a restore that completed left the app down.
     */
    public function test_a_stack_an_earlier_run_left_stopped_is_started_again(): void
    {
        $this->stopped = [['Id' => 'app1']];
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();

        $this->assertSame([['stop'], ['start']], $this->composeCommands);
    }

    public function test_a_stack_stopped_on_request_stays_stopped(): void
    {
        $this->stopped = [['Id' => 'app1']];
        $this->stoppedOnRequest = true;
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();
        $stack->startIfLeftStopped();

        $this->assertSame([['stop']], $this->composeCommands);
    }

    public function test_a_suspended_projects_stack_stays_stopped(): void
    {
        $this->stopped = [['Id' => 'app1']];
        $this->suspended = true;
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();
        $stack->startIfLeftStopped();

        $this->assertSame([['stop']], $this->composeCommands);
    }

    /** What a backup or a restore whose worker died stopped is started again when the task is retired. */
    public function test_a_stack_left_stopped_is_started_without_a_stop_first(): void
    {
        $this->stopped = [['Id' => 'app1']];

        (new AppStack($this->project()))->startIfLeftStopped();

        $this->assertSame([['start']], $this->composeCommands);
    }

    public function test_a_running_stack_or_one_with_no_containers_is_not_started(): void
    {
        $this->running = [['Id' => 'app1']];
        (new AppStack($this->project()))->startIfLeftStopped();
        $this->running = [];
        (new AppStack($this->project()))->startIfLeftStopped();

        $this->assertSame([], $this->composeCommands);
    }

    public function test_a_daemon_that_cannot_list_the_stack_counts_as_running(): void
    {
        $this->listingFails = true;
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();

        $this->assertSame([['stop'], ['start']], $this->composeCommands);
    }

    /** What a backup or a restore says in its log follows whether the stack will be started again. */
    public function test_a_stack_says_whether_it_will_start_again(): void
    {
        $this->running = [['Id' => 'app1']];
        $running = new AppStack($this->project());
        $running->stop();

        $this->running = [];
        $this->stopped = [['Id' => 'app1']];
        $this->stoppedOnRequest = true;
        $stoppedOnRequest = new AppStack($this->project());
        $stoppedOnRequest->stop();

        $this->assertTrue($running->willStart());
        $this->assertFalse($stoppedOnRequest->willStart());
    }

    /**
     * A service whose container was removed since the backup is made again: `compose start` only starts containers that
     * exist, so the restore said the app was started again while the site answered 502.
     */
    public function test_a_service_with_no_container_is_brought_up_from_the_compose_file(): void
    {
        $this->running = [['Id' => 'db1']];
        $this->services = ['db' => ['image' => 'mysql:8'], 'web' => ['image' => 'nginx']];
        $this->serviceContainers = ['db' => [['Id' => 'db1']]];
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();

        $this->assertSame([['stop'], ['up']], $this->composeCommands);
    }

    /** Every service has its container, or is scaled to none: started as it was stopped, nothing recreated. */
    public function test_a_stack_whose_services_all_have_a_container_is_only_started(): void
    {
        $this->running = [['Id' => 'db1'], ['Id' => 'web1']];
        $this->services = ['db' => ['image' => 'mysql:8'], 'web' => ['image' => 'nginx'], 'worker' => ['image' => 'busybox', 'deploy' => ['replicas' => 0]]];
        $this->serviceContainers = ['db' => [['Id' => 'db1']], 'web' => [['Id' => 'web1']]];
        $stack = new AppStack($this->project());

        $stack->stop();
        $stack->start();

        $this->assertSame([['stop'], ['start']], $this->composeCommands);
    }

    public function test_a_start_without_a_stop_starts_nothing(): void
    {
        $this->running = [['Id' => 'app1']];

        (new AppStack($this->project()))->start();

        $this->assertSame([], $this->composeCommands);
    }

    private function project(): Project
    {
        $test = $this;
        $system = new class($test) extends System
        {
            public function __construct(private AppStackTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return $this->test->answer(array_values((array) $cmd));
            }
        };

        $dind = $this->createStub(Dind::class);
        $dind->method('system')->willReturn($system);
        $dind->method('username')->willReturn('alice');
        $dind->method('homeDirPath')->willReturn('/home/alice');
        $dind->method('userAppCompose')->willReturnCallback(fn () => AccountStack::compose('alice'));
        $dind->method('userAppComposeProjectName')->willReturn('project');
        $dind->method('accountDaemon')->willReturnCallback(static fn (): AccountDaemon => new AccountDaemon($dind));
        $dind->method('shell')->willReturnCallback(static fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('app')->willReturn(null);

        $user = $this->createStub(User::class);
        $user->method('isAppStoppedByRequest')->willReturnCallback(fn (): bool => $this->stoppedOnRequest);
        $user->method('isSuspended')->willReturnCallback(fn (): bool => $this->suspended);

        $project = $this->createStub(Project::class);
        $project->method('runtime')->willReturn($dind);
        $project->method('username')->willReturn('alice');
        $project->method('model')->willReturn($user);

        return $project;
    }

    /** @param list<string> $argv */
    public function answer(array $argv): string
    {
        if (LocalRoot::action($argv) === 'account-docker.listContainers') {
            if ($this->listingFails) {
                throw new \RuntimeException('Cannot connect to the Docker daemon');
            }

            foreach ($argv as $value) {
                if (str_contains($value, 'com.docker.compose.service=')) {
                    return (string) json_encode($this->serviceContainers[substr($value, strpos($value, '=') + 1)] ?? []);
                }
            }

            return (string) json_encode(in_array('all', $argv, true) ? [...$this->running, ...$this->stopped] : $this->running);
        }

        $compose = LocalRoot::composeCommand($argv);
        if (in_array('config', $compose, true)) {
            return (string) json_encode(['services' => $this->services]);
        }
        if ($compose !== []) {
            $this->composeCommands[] = array_values(array_intersect($compose, ['stop', 'start', 'up']));
        }

        return '';
    }
}
