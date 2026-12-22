<?php

namespace Tests\Integration\System\Project\Dind;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Dind\DindHostBuilder;
use App\Lib\Deploy\Engine\ContainerEngine;
use App\Lib\Deploy\Platform\Strategies;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountDaemon;
use App\System\Project\Dind\ContainerOperations;
use App\System\Project\Dind\DeployStrategy;
use App\System\Project\Dind\InnerBuildGuard;
use App\System\Project\Dind\ProjectEnvironment;
use App\System\Project\Dind\ShellOperations;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AccountStack;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * Project and service actions around the compose call itself: refused actions, the run file
 * regenerated before a compose project's `up`, cleanups that fail quietly, a stop that fails loudly,
 * and the last partial line of a followed log.
 */
class ContainerOperationsEdgesTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    /** Compose subcommands that fail. */
    private array $failing = [];

    private bool $pruneFails = false;

    /** @var list<array{string, ?string}> */
    private array $refreshed = [];

    private ?string $strategy = null;

    private bool $markFails = false;

    private bool $accountRuns = true;

    private ?string $runFile = null;

    private ?string $escape = null;

    /** The command the compose files escape after; from the start when null. */
    private ?string $escapeAfter = null;

    /** @var list<array{string, string}> */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['env.DIND_RUNTIME' => 'privileged']);
    }

    public function test_an_action_that_is_not_one_is_refused_before_anything_runs(): void
    {
        $operations = $this->operations();

        try {
            $operations->projectAction('exec');
            $this->fail('a project action that is not one ran');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Invalid project action: exec', $e->getMessage());
        }
        try {
            $operations->serviceAction('app', 'down');
            $this->fail('a service action that is not one ran');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Invalid service action: down', $e->getMessage());
        }
        $this->assertSame([], $this->ran);
    }

    public function test_a_compose_projects_up_regenerates_its_run_file_first(): void
    {
        $this->strategy = Strategies::COMPOSE;

        $result = $this->operations()->projectAction('up');

        $this->assertSame(0, $result['exit_code'], $result['stderr']);
        $this->assertSame([['/home/alice/project', '1001:1001']], $this->refreshed);
        $this->assertContains('compose up', $this->ran);
    }

    public function test_an_empty_projects_up_makes_its_welcome_site_start_without_an_env_file(): void
    {
        $this->runFile = "services:\n  app:\n    image: nginx:alpine\n    env_file:\n      - .env\n    labels:\n      panelalpha.generated: static-bootstrap\n";

        $result = $this->operations()->projectAction('up');

        $this->assertSame(0, $result['exit_code'], $result['stderr']);
        $this->assertSame([], $this->refreshed);
        $this->assertCount(1, $this->written);
        $this->assertSame('/home/alice/project/'.EngineArtifacts::RUN_COMPOSE, $this->written[0][0]);
        $this->assertSame(
            [['path' => '.env', 'required' => false]],
            Yaml::parse($this->written[0][1])['services']['app']['env_file']
        );
        $this->assertLessThan(array_search('compose up', $this->ran, true), array_search('write run file', $this->ran, true));
    }

    public function test_a_deployed_projects_up_leaves_its_run_file_to_the_deploy(): void
    {
        $this->strategy = Strategies::STATIC;
        $this->runFile = "services:\n  app:\n    env_file:\n      - .env\n    labels:\n      panelalpha.generated: static-bootstrap\n";

        $result = $this->operations()->projectAction('up');

        $this->assertSame(0, $result['exit_code'], $result['stderr']);
        $this->assertSame([], $this->written);
    }

    public function test_a_deployed_projects_up_does_not_start_a_run_file_that_reaches_what_hosting_refuses(): void
    {
        $this->strategy = Strategies::STATIC;
        $this->escape = 'Not started: the compose files reach what hosting does not allow (docker-compose.panelalpha.yml: app: volume /var/run/docker.sock:/srv/docker.sock).';

        foreach (['up', 'pull'] as $action) {
            $result = $this->operations()->projectAction($action);

            $this->assertSame(1, $result['exit_code']);
            $this->assertStringStartsWith('Not started:', $result['stderr']);
        }
        $this->assertSame([], array_values(array_filter($this->ran, static fn (string $ran): bool => str_starts_with($ran, 'compose '))));

        $this->assertSame(0, $this->operations()->projectAction('restart')['exit_code']);
    }

    public function test_compose_files_written_while_the_images_were_pulled_are_checked_before_the_up(): void
    {
        $this->strategy = Strategies::STATIC;
        $this->escape = 'Not started: the compose files reach what hosting does not allow (x).';
        $this->escapeAfter = 'compose pull';

        $result = $this->operations()->projectAction('pull');

        $this->assertSame(1, $result['exit_code']);
        $this->assertStringStartsWith('Not started:', $result['stderr']);
        $this->assertContains('compose pull', $this->ran);
        $this->assertSame([], preg_grep('/^compose up/', $this->ran));
    }

    public function test_a_down_whose_volume_cleanup_fails_still_succeeds(): void
    {
        $this->pruneFails = true;

        $result = $this->operations()->projectAction('down');

        $this->assertSame(0, $result['exit_code']);
        $this->assertSame(['compose down', 'account-docker.pruneAnonymousVolumes'], $this->ran);
    }

    public function test_a_start_whose_stopped_flag_cannot_be_cleared_still_succeeds(): void
    {
        $this->markFails = true;

        $result = $this->operations()->projectAction('restart');

        $this->assertSame(0, $result['exit_code']);
        $this->assertContains('compose restart', $this->ran);
    }

    public function test_a_stop_that_fails_is_thrown_with_the_compose_error(): void
    {
        $this->failing = ['stop'];

        try {
            $this->operations()->composeStop();
            $this->fail('a failed stop returned');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('compose stop failed: ', $e->getMessage());
            $this->assertStringContainsString('cannot stop: daemon busy', $e->getMessage());
        }
    }

    /** A new account container lacks the images the project's daemon held: only a rebuild brings the project back. */
    public function test_an_action_without_the_account_container_is_refused_with_a_rebuild_as_the_way_out(): void
    {
        $this->accountRuns = false;
        $this->failing = ['up', 'restart'];
        $actions = [
            'project up' => fn (ContainerOperations $operations): array => $operations->projectAction('up'),
            'service restart' => fn (ContainerOperations $operations): array => $operations->serviceAction('app', 'restart'),
        ];

        foreach ($actions as $what => $action) {
            try {
                $action($this->operations());
                $this->fail("{$what} without the account container answered as a Docker failure");
            } catch (ProblemException $e) {
                $this->assertSame(409, $e->status, $what);
                $this->assertSame('account_container_down', $e->problems[0]['code'], $what);
                $this->assertStringContainsString('rebuild the project', $e->problems[0]['message'], $what);
                $this->assertStringNotContainsString('daemon busy', $e->problems[0]['message'], $what);
            }
        }
    }

    public function test_an_action_that_fails_while_the_account_container_runs_answers_with_its_error(): void
    {
        $this->failing = ['up'];

        $result = $this->operations()->projectAction('up');

        $this->assertSame(1, $result['exit_code']);
        $this->assertStringContainsString('daemon busy', $result['stderr']);
    }

    public function test_a_followed_log_ending_mid_line_hands_over_the_rest(): void
    {
        $lines = [];

        $this->operations()->followServiceLogs('app', 10, null, function (string $line, ?string $at) use (&$lines): void {
            $lines[] = [$line, $at];
        });

        $this->assertSame([
            ['listening on 3000', '2026-11-20T08:00:00.000000000Z'],
            ['request served', '2026-11-20T08:00:01.000000000Z'],
        ], $lines);
    }

    private function operations(): ContainerOperations
    {
        $system = $this->createStub(System::class);
        $system->method('exec')->willReturnCallback(function (string|array $cmd): string {
            $argv = array_values((array) $cmd);
            $action = (string) LocalRoot::action($argv);
            if (str_starts_with($action, 'account-docker.')) {
                $this->ran[] = $action;
                if ($this->pruneFails && $action === 'account-docker.pruneAnonymousVolumes') {
                    throw new \RuntimeException('prune refused');
                }

                return '';
            }
            if (preg_grep('/^build-guard/', $argv)) {
                return '';
            }
            $sub = AccountStack::subcommand($argv)[0] ?? '?';
            $this->ran[] = 'compose ' . $sub;
            if (in_array($sub, $this->failing, true)) {
                throw new \RuntimeException('cannot stop: daemon busy');
            }

            return '';
        });
        $system->method('runProcessWithCallbacks')->willReturnCallback(
            function (array $cmd, array $env, int $timeout, ?callable $onStart = null, ?callable $onOutput = null): Process {
                $onOutput(Process::OUT, "2026-11-20T08:00:00.000000000Z listening on 3000\n2026-11-20T08:00:01.000000000Z req");
                $onOutput(Process::OUT, 'uest served');

                return $this->createStub(Process::class);
            }
        );

        $runPath = '/home/alice/project/'.EngineArtifacts::RUN_COMPOSE;
        $fs = $this->createStub(Filesystem::class);
        $fs->method('fileExists')->willReturnCallback(fn (string $path): bool => $path === $runPath && $this->runFile !== null);
        $fs->method('fileGetContents')->willReturnCallback(fn (): string => (string) $this->runFile);
        $fs->method('writeFileReplacingPath')->willReturnCallback(function (string $path, string $contents): void {
            $this->ran[] = 'write run file';
            $this->written[] = [$path, $contents];
        });
        $system->method('filesystem')->willReturn($fs);

        $engine = $this->createStub(ContainerEngine::class);
        $engine->method('hostBuilder')->willReturn(new DindHostBuilder('8192m'));

        $user = $this->createStub(ModelsUser::class);
        $user->method('effectiveMemoryLimit')->willReturn(1024);
        $user->method('getDeployStrategy')->willReturn($this->strategy);
        $user->method('getChownString')->willReturn('1001:1001');
        $user->method('linuxIds')->willReturn([1001, 1001]);
        if ($this->markFails) {
            $user->method('markAppStoppedByRequest')->willThrowException(new \RuntimeException('database gone'));
        }

        $refreshed = &$this->refreshed;
        $strategy = $this->createStub(DeployStrategy::class);
        $strategy->method('refreshComposeRunFile')->willReturnCallback(function (string $dir, ?string $chown) use (&$refreshed): void {
            $refreshed[] = [$dir, $chown];
        });

        $project = $this->createStub(Dind::class);
        $project->method('system')->willReturn($system);
        $project->method('engine')->willReturn($engine);
        $project->method('username')->willReturn('alice');
        $project->method('homeDirPath')->willReturn('/home/alice');
        $project->method('userAppDirPath')->willReturn('/home/alice/project');
        $project->method('composeFilePath')->willReturn('/opt/users/alice/docker-compose.yml');
        $project->method('userModel')->willReturn($user);
        $project->method('isRunning')->willReturnCallback(fn (): bool => $this->accountRuns);
        $project->method('strategy')->willReturn($strategy);
        $environment = $this->createStub(ProjectEnvironment::class);
        if ($this->escape !== null) {
            $environment->method('refuseEscapingComposeFiles')->willReturnCallback(function (): void {
                if ($this->escapeAfter === null || in_array($this->escapeAfter, $this->ran, true)) {
                    throw new \RuntimeException((string) $this->escape);
                }
            });
        }
        $project->method('environment')->willReturn($environment);
        $project->method('userAppCompose')->willReturnCallback(fn () => AccountStack::compose('alice'));
        $shell = new ShellOperations($project);
        $project->method('shell')->willReturn($shell);
        $project->method('innerBuildGuard')->willReturn(new InnerBuildGuard($project));
        $project->method('accountDaemon')->willReturnCallback(fn (): AccountDaemon => new AccountDaemon($project));

        return new ContainerOperations($project, $shell);
    }
}
