<?php

namespace Tests\Integration\System\Project\Dind;

use App\Exceptions\BuildStalledException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\System;
use App\System\Privileged;
use App\System\Privileged\BuildContainer;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\ShellOperations;
use Symfony\Component\Process\Process;
use Tests\Integration\System\Project\SuccessfulProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A build runs on the account's daemon, so it is watched by the account's cgroup and stopped by the containers
 * carrying its tag on that daemon; a command that runs neither there nor in the account's container is never busy.
 */
class ShellOperationsHostStepTest extends TestCase
{
    private string $username = '';

    /** @var list<list<string>> */
    private array $execs = [];

    /** @var list<list<string>> */
    private array $processes = [];

    private string $tagged = '[]';

    private ?\Throwable $listFails = null;

    private string $cpu = '';

    private string $work = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->username = 'shhost'.bin2hex(random_bytes(3));
        $username = $this->username;
        $this->beforeApplicationDestroyed(static fn () => DeployLogger::deleteUserLogs($username));
    }

    /** Two cgroup samples taken with a BuildKit RUN step spinning: about two cores. */
    public function test_a_build_is_busy_by_the_cpu_of_the_accounts_cgroup(): void
    {
        $this->cpu = "231.41 353554173\n233.41 357587418\n";

        $this->assertTrue($this->shell()->stepIsBusy($this->build(), 'abc'));
        $this->assertSame([], array_filter($this->execs, static fn (array $argv): bool => str_starts_with((string) LocalRoot::action($argv), 'docker.')));
    }

    public function test_an_idle_account_leaves_a_build_idle(): void
    {
        $this->cpu = "289.19 395156634\n291.20 395166770\n";

        $this->assertFalse($this->shell()->stepIsBusy($this->build(), 'abc'));
    }

    public function test_any_other_command_is_never_busy(): void
    {
        $this->assertFalse($this->shell()->stepIsBusy(['true'], 'abc'));
        $this->assertSame([], $this->execs);
    }

    /** A step that prints nothing while it downloads a large package still moves the account's counter. */
    public function test_a_build_moves_its_work_counter_by_the_accounts_cpu_and_io(): void
    {
        $this->work = "1500000 3145728\n";

        $this->assertSame(4, $this->shell()->stepWork($this->build(), 'abc'));
    }

    public function test_a_counter_that_cannot_be_read_leaves_the_cpu_probe_to_decide(): void
    {
        $this->work = "sed: can't read /sys/fs/cgroup/cpu.stat: No such file or directory\n";

        $this->assertNull($this->shell()->stepWork($this->build(), 'abc'));
    }

    public function test_a_step_that_is_not_a_build_has_no_work_counter(): void
    {
        $this->assertNull($this->shell()->stepWork(['true'], 'abc'));
        $this->assertSame([], $this->execs);
    }

    public function test_a_stalled_build_has_its_tagged_containers_removed_from_the_accounts_daemon(): void
    {
        $this->tagged = '[{"Id":"c9"}]';
        $logger = DeployLogger::start($this->username);

        try {
            $this->shell()->streamProcess($this->build(), [], 60, $logger);
            $this->fail('the stalled step is thrown');
        } catch (BuildStalledException $e) {
            $this->assertSame('no output for 900s', $e->getMessage());
        }

        $listed = array_values(array_filter($this->execs, static fn (array $argv): bool => LocalRoot::action($argv) === 'account-docker.listContainers'));
        $this->assertCount(1, $listed);
        $this->assertContains(ShellOperations::STEP_LABEL.'='.$this->stepTag($listed[0]), LocalRoot::values($listed[0]));
        $removed = $this->removals();
        $this->assertCount(1, $removed);
        $this->assertSame([$this->username, 'force', 'volumes', 'c9'], LocalRoot::values($removed[0]));
    }

    public function test_a_stalled_build_with_nothing_left_running_removes_nothing(): void
    {
        try {
            $this->shell()->streamProcess($this->build(), [], 60, DeployLogger::start($this->username));
        } catch (BuildStalledException) {
        }

        $this->assertSame([], $this->removals());
    }

    public function test_a_stalled_build_whose_containers_cannot_be_listed_is_reported(): void
    {
        $this->listFails = new \RuntimeException('docker is not running');
        $logger = DeployLogger::start($this->username);

        try {
            $this->shell()->streamProcess($this->build(), [], 60, $logger);
            $this->fail('the stalled step is thrown');
        } catch (BuildStalledException) {
        }

        $this->assertContains(
            'Could not stop what the step left running: docker is not running',
            array_column($logger->entries(), 'msg')
        );
        $this->assertSame([], $this->removals());
    }

    /** @return list<string> */
    private function build(): array
    {
        return Privileged::accountDocker($this->username)->build(
            new BuildContainer('2g', ['/app' => '/home/'.$this->username.'/project'], '/app', [], 'node:22'),
            [],
            ['sh', '-c', 'npm ci']
        );
    }

    /** @param  list<string>  $listed */
    private function stepTag(array $listed): string
    {
        foreach (LocalRoot::values($listed) as $value) {
            if (str_starts_with($value, ShellOperations::STEP_LABEL.'=')) {
                return substr($value, strlen(ShellOperations::STEP_LABEL) + 1);
            }
        }

        return '';
    }

    /** @return list<list<string>> */
    private function removals(): array
    {
        return array_values(array_filter($this->processes, static fn (array $argv): bool => LocalRoot::action($argv) === 'account-docker.removeContainers'));
    }

    private function shell(): ShellOperations
    {
        $harness = $this;
        $system = new class($harness) extends System
        {
            public function __construct(private object $harness) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return $this->harness->answerExec(array_values((array) $cmd));
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return $this->harness->answerProcess(array_values((array) $cmd));
            }

            public function runProcessWithCallbacks(string|array $cmd, array $env = [], int $timeout = 600, ?callable $onStart = null, ?callable $onOutput = null, ?StepWatchdog $watchdog = null): Process
            {
                throw new BuildStalledException('no output for 900s');
            }
        };

        $dind = $this->createStub(Dind::class);
        $dind->method('username')->willReturn($this->username);
        $dind->method('homeDirPath')->willReturn('/home/'.$this->username);
        $dind->method('composeFilePath')->willReturn('/opt/users/'.$this->username.'/docker-compose.yml');
        $dind->method('system')->willReturn($system);
        $dind->method('accountDaemon')->willReturn(new AccountDaemon($dind));

        return new ShellOperations($dind);
    }

    /** @param list<string> $argv */
    public function answerExec(array $argv): string
    {
        $this->execs[] = $argv;
        if (LocalRoot::action($argv) === 'account-docker.listContainers') {
            if ($this->listFails !== null) {
                throw $this->listFails;
            }

            return $this->tagged;
        }
        $script = implode(' ', $argv);
        if (str_contains($script, '/proc/uptime')) {
            return $this->cpu;
        }

        return str_contains($script, 'cpu.stat') ? $this->work : '';
    }

    /** @param list<string> $argv */
    public function answerProcess(array $argv): Process
    {
        $this->processes[] = $argv;

        return SuccessfulProcess::for($argv);
    }
}
