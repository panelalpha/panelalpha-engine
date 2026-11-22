<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\Compose\DeployCompose;
use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\AppLauncher;
use App\System\Project\Dind\InnerBuildGuard;
use App\System\Project\Dind\InnerDocker;
use App\System\Project\Dind\RegistryLogin;
use App\System\Project\Dind\ShellOperations;
use Symfony\Component\Process\Process;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Monitoring's "Bind for <any address>:8080 failed: port is already allocated" on
 * every rebuild: a container the project left behind still holds the port. The
 * launcher removes it and starts the new version once more, and names whatever
 * holds the port when it still cannot be published.
 */
class AppLauncherPortRetryTest extends TestCase
{
    private const BIND_FAILED = 'Error response from daemon: failed to set up container networking: '
        .'driver failed programming external connectivity on endpoint project-app-1 (abc): '
        .'Bind for '.TestNetwork::ANY.':8080 failed: port is already allocated';

    /** @var list<string> the compose subcommands run, in order */
    private array $ran = [];

    /** @var list<string> the docker commands the account ran through System */
    private array $docker = [];

    /** What `docker ps --all --filter publish=8080` answers. */
    private string $holders = "aaa111 project-app-1 exited app project\n";

    public function test_a_start_that_cannot_publish_its_port_frees_it_and_tries_once_more(): void
    {
        $result = $this->launcher()->start();

        $this->assertSame(
            ['up -d --remove-orphans --build', 'up -d --remove-orphans --build'],
            $this->ups(),
            'the start is retried exactly once'
        );
        $this->assertNotEmpty(
            array_filter(
                $this->docker,
                static fn (string $l): bool => str_contains($l, "'rm'") && str_contains($l, 'aaa111')
            ),
            'the container still holding the port was removed: '.implode(' | ', $this->docker)
        );
        // Both attempts fail in this fake: the reported failure names what holds the port.
        $this->assertStringContainsString(
            'Port 8080 is already allocated inside the account by the container project-app-1 '
               ."(service 'app' of the compose project 'project')",
            (string) $result['stderr']
        );
    }

    /** A port held by something the project does not own is named, never removed. */
    public function test_a_foreign_holder_is_named_and_never_removed(): void
    {
        $this->holders = "bbb222 manual-nginx running <none> <none>\n";

        $result = $this->launcher()->start();

        $this->assertCount(1, $this->ups(), 'nothing was freed, so the start is not retried');
        $this->assertSame([], $this->removals());
        $this->assertStringContainsString(
            'already allocated inside the account by the container manual-nginx',
            (string) $result['stderr']
        );
    }

    /** A failure that is not about a port is left exactly as compose reported it. */
    public function test_another_failure_is_not_retried(): void
    {
        $this->upsError = 'no such image: panelalpha-nope:latest';

        $result = $this->launcher()->start();

        $this->assertCount(1, $this->ups());
        $this->assertSame([], $this->removals());
        $this->assertStringContainsString('no such image', (string) $result['stderr']);
    }

    /** @var string the stderr of the failing `up` */
    private string $upsError = self::BIND_FAILED;

    /** @return list<string> */
    private function ups(): array
    {
        return array_values(array_filter($this->ran, static fn (string $c): bool => str_starts_with($c, 'up ')));
    }

    /** @return list<string> */
    private function removals(): array
    {
        return array_values(array_filter(
            $this->docker,
            static fn (string $l): bool => str_contains($l, "'rm'") && str_contains($l, "'-f'")
        ));
    }

    private function launcher(): AppLauncher
    {
        $ran = &$this->ran;
        $docker = &$this->docker;
        $holders = $this->holders;
        $upsError = $this->upsError;

        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('fileGetContents')->willReturn(GeneratedCompose::withProcesses(
            DeployCompose::dockerfile('Dockerfile', 3000),
            []
        ));

        $system = new class($ran, $docker, $holders, $upsError, $filesystem) extends System
        {
            /**
             * @param  list<string>  $ran
             * @param  list<string>  $docker
             */
            public function __construct(
                private array &$ran,
                private array &$docker,
                private string $holders,
                private string $upsError,
                private Filesystem $files,
            ) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $line = is_array($cmd) ? implode(' ', $cmd) : $cmd;
                $this->docker[] = $line;
                if (str_contains($line, 'config')) {
                    return '{"name":"project"}';
                }
                if (preg_match('/publish=(\d+)/', $line) === 1) {
                    return $this->holders;
                }

                return '';
            }

            public function filesystem(): Filesystem
            {
                return $this->files;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = array_values((array) $cmd);
                $at = array_search('compose', $argv, true);
                $sub = $at === false ? [] : array_slice($argv, $at + 1);
                $sub = array_values(array_filter($sub, static fn (string $a): bool => $a !== '--'));
                if ($sub !== []) {
                    $this->ran[] = implode(' ', $sub);
                }
                $script = ($sub[0] ?? null) === 'up'
                    ? 'echo '.escapeshellarg($this->upsError).' >&2; exit 1'
                    : 'exit 0';
                $process = new Process(['sh', '-c', $script]);
                $process->run();

                return $process;
            }

            public function runProcessWithCallbacks(
                string|array $cmd,
                array $env = [],
                int $timeout = 600,
                ?callable $onStart = null,
                ?callable $onOutput = null,
                ?StepWatchdog $watchdog = null,
            ): Process {
                return $this->runProcess($cmd, $env, $timeout);
            }
        };

        $inner = $this->createStub(InnerDocker::class);
        $inner->method('canAggressivelyReclaim')->willReturn(false);

        $user = new User;
        $user->username = 'port-'.bin2hex(random_bytes(4));
        $user->setDetails(['deploy_strategy' => 'dockerfile']);

        $project = $this->createStub(Dind::class);
        $project->method('innerBuildGuard')->willReturn(new InnerBuildGuard($project));
        $project->method('innerDocker')->willReturn($inner);
        $project->method('system')->willReturn($system);
        $project->method('username')->willReturn($user->username);
        $project->method('userModel')->willReturn($user);
        $project->method('composeFilePath')->willReturn('/users/acme/docker-compose.yml');
        $project->method('userAppComposeFileToRun')->willReturn('/home/acme/.panelalpha/docker-compose.yml');
        $project->method('userAppDirPath')->willReturn('/home/acme/project');
        $project->method('userAppComposeCommand')->willReturnCallback(
            static fn (array $rest): array => ['docker', 'compose', '--', ...$rest]
        );
        $project->method('registryLogin')->willReturn(new RegistryLogin($project));
        $project->method('shell')->willReturn(new ShellOperations($project));

        return new AppLauncher($project);
    }
}
