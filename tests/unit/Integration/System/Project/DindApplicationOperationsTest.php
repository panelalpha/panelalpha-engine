<?php

namespace Tests\Integration\System\Project;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\AppCertificate;
use App\System\Project\Dind\Generation\GenerationState;
use App\System\Project\Dind\ShellOperations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\Support\AccountStack;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class DindApplicationOperationsTest extends TestCase
{
    private string $tmpRoot;
    private string $homeRoot;

    /** @var list<string|list<string>> */
    private array $executed = [];

    /** What the account daemon lists as its volumes. */
    private string $volumes = '[]';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/pa-dind-app-ops-' . bin2hex(random_bytes(4));
        $this->homeRoot = $this->tmpRoot . '/home';
        mkdir($this->tmpRoot . '/users/alice', 0777, true);
        mkdir($this->homeRoot . '/alice/project', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_abort_running_deploy_targets_inner_compose_not_outer_delete(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'express']);
        $outerCompose = $this->tmpRoot . '/users/alice/docker-compose.yml';
        file_put_contents($outerCompose, "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $project = $this->dind($model);
        $project->app()->abortRunningDeploy();

        $flat = $this->flattenExecuted();
        $this->assertStringContainsString('down', $flat);
        $this->assertStringContainsString('remove-orphans', $flat);
        $this->assertStringNotContainsString(implode(' ', Privileged::docker()->forceRemoveContainer('alice')), $flat);
    }

    public function test_abort_running_deploy_keeps_volumes_unless_asked(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");
        $aggregate = new ProjectAggregate($this->recordingSystem(), $model);

        $aggregate->abortRunningDeploy();
        $this->assertSame([['down', '--remove-orphans']], $this->composeDowns());

        $this->executed = [];
        $aggregate->abortRunningDeploy(removeVolumes: true);
        $this->assertSame([['down', '-v', '--remove-orphans']], $this->composeDowns());
    }

    public function test_cancelling_a_redeploy_leaves_the_live_version_up(): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");
        // What a redeploy notes before it prepares anything, when it finds the app running.
        (new GenerationState('alice'))->put(GenerationState::ROUTES, ['containers' => ['project-app-1']]);

        (new ProjectAggregate($this->recordingSystem(), $model))->cancelRunningDeploy();

        $this->assertSame([], $this->composeDowns());
        $flat = $this->flattenExecuted();
        $this->assertStringNotContainsString('prune', $flat);
        $this->assertStringNotContainsString('service docker stop', $flat);
    }

    public function test_cancelling_a_first_deploy_still_takes_its_stack_down(): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        (new ProjectAggregate($this->recordingSystem(), $model))->cancelRunningDeploy();

        $this->assertSame([['down', '--remove-orphans']], $this->composeDowns());
        $this->assertStringNotContainsString('service docker stop', $this->flattenExecuted(), 'the account\'s dockerd stays up');
    }

    /** With no running deploy to date them against, the volumes stay. */
    public function test_a_first_deploy_stopped_for_disk_takes_its_stack_down_and_keeps_its_volumes(): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $this->assertTrue($this->dind($model)->takeDownFirstDeployStack());

        $this->assertSame([['down', '--remove-orphans']], $this->composeDowns());
        $this->assertStringNotContainsString('service docker stop', $this->flattenExecuted(), 'the reclaim after it needs dockerd');
    }

    /** What the stack wrote into the volume it made kept the account over its limit after the failure. */
    public function test_a_first_deploy_stopped_for_disk_takes_down_the_volumes_it_made(): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");
        $deploy = DeployLogger::start('alice');
        $this->volumes = (string) json_encode([
            self::volume('project_data', time(), ['com.docker.compose.project' => 'project', 'com.docker.compose.volume' => 'data']),
            self::volume(str_repeat('ab', 32), time(), ['com.docker.volume.anonymous' => '']),
        ]);

        $this->assertTrue($this->dind($model)->takeDownFirstDeployStack());

        $this->assertSame([['down', '-v', '--remove-orphans']], $this->composeDowns());
        $deploy->finish(DeployLogger::STATUS_FAILED);
    }

    /**
     * A volume older than the deploy held data before it: filled from a backup, a template or another project, or
     * written by an earlier attempt.
     *
     * @param list<array<string, mixed>> $volumes
     */
    #[DataProvider('volumesThatHeldDataBefore')]
    public function test_a_first_deploy_stopped_for_disk_keeps_volumes_that_held_data_before_it(array $volumes): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");
        $deploy = DeployLogger::start('alice');
        $this->volumes = (string) json_encode($volumes);

        $this->assertTrue($this->dind($model)->takeDownFirstDeployStack());

        $this->assertSame([['down', '--remove-orphans']], $this->composeDowns());
        $deploy->finish(DeployLogger::STATUS_FAILED);
    }

    /** @return array<string, array{list<array<string, mixed>>}> */
    public static function volumesThatHeldDataBefore(): array
    {
        $compose = ['com.docker.compose.project' => 'project', 'com.docker.compose.volume' => 'data'];

        return [
            'made by compose before the deploy' => [[self::volume('project_data', time() - 3600, $compose)]],
            'one of two made before the deploy' => [[
                self::volume('project_data', time() - 3600, $compose),
                self::volume('project_cache', time(), ['com.docker.compose.project' => 'project', 'com.docker.compose.volume' => 'cache']),
            ]],
            'made by a restore, not compose' => [[self::volume('project_data', time() + 1, null)]],
            'anonymous, made before the deploy' => [[self::volume(str_repeat('ab', 32), time() - 3600, ['com.docker.volume.anonymous' => ''])]],
            'no creation time' => [[['Name' => 'project_data', 'Driver' => 'local', 'Labels' => $compose]]],
        ];
    }

    /**
     * @param ?array<string, string> $labels
     * @return array<string, mixed>
     */
    private static function volume(string $name, int $createdAt, ?array $labels): array
    {
        return ['Name' => $name, 'Driver' => 'local', 'Labels' => $labels, 'CreatedAt' => gmdate('Y-m-d\TH:i:s\Z', $createdAt)];
    }

    /** @param array<string, mixed> $details */
    #[DataProvider('deployedBefore')]
    public function test_a_redeploy_stopped_for_disk_leaves_its_stack_up(array $details): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose'] + $details);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $this->assertFalse($this->dind($model)->takeDownFirstDeployStack());

        $this->assertSame([], $this->composeDowns());
    }

    /**
     * Cancelled right after "Deploy started", before the redeploy noted the
     * running app: nothing is recorded yet, and the live version stays up.
     *
     * @param array<string, mixed> $details
     */
    #[DataProvider('deployedBefore')]
    public function test_cancelling_a_redeploy_before_it_noted_the_running_app_leaves_it_up(array $details): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose'] + $details);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        (new ProjectAggregate($this->recordingSystem(), $model))->cancelRunningDeploy();

        $this->assertSame([], $this->composeDowns());
        $this->assertStringNotContainsString('prune', $this->flattenExecuted());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function deployedBefore(): array
    {
        return [
            'after a success' => [['deployment_status' => 'success']],
            'after a partial deploy' => [['deployment_status' => 'partial']],
            'after a failed redeploy' => [['deployment_status' => 'failed', 'deployed_before' => true]],
        ];
    }

    /** The app was stopped, and the redeploy noted it: what the redeploy created is looked for, not the stack taken down. */
    public function test_cancelling_a_redeploy_of_a_stopped_app_looks_for_what_it_created(): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose', 'deployment_status' => 'success']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");
        $deploy = DeployLogger::start('alice');
        (new GenerationState('alice'))->put(GenerationState::STOPPED, ['owner' => GenerationState::owner()]);

        (new ProjectAggregate($this->recordingSystem(), $model))->cancelRunningDeploy();

        $this->assertSame([], $this->composeDowns());
        $this->assertStringContainsString('account-docker.listContainers -- alice all 2 label com.docker.compose.project=project label com.docker.compose.config-hash', $this->flattenExecuted());
        $this->assertStringNotContainsString('prune', $this->flattenExecuted());
        $deploy->finish(DeployLogger::STATUS_CANCELLED);
    }

    /** A first deploy that failed never served: a retry cancelled still has its stack taken down. */
    public function test_cancelling_a_retry_of_a_failed_first_deploy_takes_its_stack_down(): void
    {
        $this->app->useStoragePath($this->tmpRoot . '/storage');
        $model = $this->dindModel(['deploy_strategy' => 'compose', 'deployment_status' => 'failed']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        (new ProjectAggregate($this->recordingSystem(), $model))->cancelRunningDeploy();

        $this->assertSame([['down', '--remove-orphans']], $this->composeDowns());
    }

    public function test_start_application_does_not_delete_project(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'static']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $aggregate = new ProjectAggregate($this->recordingSystem(), $model);
        $runtime = $aggregate->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        $runtime->app()->start();

        $flat = $this->flattenExecuted();
        $this->assertStringContainsString('up', $flat);
        $this->assertStringNotContainsString(implode(' ', Privileged::docker()->forceRemoveContainer('alice')), $flat);
        $this->assertFileExists($runtime->composeFilePath());
    }

    public function test_project_abort_delegates_without_outer_stack_removal(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'php']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $aggregate = new ProjectAggregate($this->recordingSystem(), $model);
        $aggregate->abortRunningDeploy();

        $flat = $this->flattenExecuted();
        $this->assertStringContainsString('down', $flat);
        $this->assertStringNotContainsString(implode(' ', Privileged::docker()->forceRemoveContainer('alice')), $flat);
    }

    public function test_deprovision_runs_inner_teardown_then_outer_remove(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'express']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $aggregate = new class ($this->recordingSystem(), $model) extends ProjectAggregate {
            public function tearDownLinuxIsolation(): void
            {
                // Isolation teardown is not under test here.
            }
        };

        $aggregate->deprovision();

        $flat = $this->flattenExecuted();
        $downPos = strpos($flat, 'down');
        $rmPos = strpos($flat, implode(' ', Privileged::docker()->forceRemoveContainer('alice')));
        $this->assertNotFalse($downPos);
        $this->assertNotFalse($rmPos);
        $this->assertLessThan($rmPos, $downPos);
    }

    public function test_deleting_a_project_still_removes_the_app_volumes(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'compose']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services:\n  app:\n    image: test\n");

        $aggregate = new class ($this->recordingSystem(), $model) extends ProjectAggregate {
            public function tearDownLinuxIsolation(): void
            {
            }
        };
        $aggregate->deprovision();

        // The app and its volumes live in the account's own Docker store, which goes with its ~/docker once the
        // account container is down: nothing is taken down inside the account first.
        $this->assertSame([], $this->composeDowns());
        $this->assertContains(
            Privileged::compose($this->tmpRoot . '/users/alice/docker-compose.yml')->downWithVolumes(),
            $this->executed
        );
    }

    public function test_app_certificate_remember_records_missing_ssl_when_no_certificate(): void
    {
        $domain = new DomainModel();
        $domain->domain = 'app.example.test';
        $domain->ssl = true;

        $model = new class extends ModelsUser {
            /** @var list<array<string, mixed>> */
            public array $savedDetails = [];

            public ?DomainModel $mainDomain = null;

            public function save(array $options = []): bool
            {
                $this->savedDetails[] = $this->getDetails();

                return true;
            }

            // getMainDomain() queries the database; hand the fixture back instead.
            public function getMainDomain(): ?DomainModel
            {
                return $this->mainDomain;
            }
        };
        $model->username = 'alice';
        $model->setDetails(['template' => 'dind', 'deploy_strategy' => 'static']);
        $model->setRelation('domains', collect([$domain]));
        $model->mainDomain = $domain;

        $runtime = $this->dind($model);
        $runtime->appCertificate()->remember();

        $this->assertNotEmpty($model->savedDetails);
        $last = end($model->savedDetails);
        $this->assertSame('missing', $last[AppCertificate::DETAIL]['status'] ?? null);
        $this->assertSame('app.example.test', $last[AppCertificate::DETAIL]['domain'] ?? null);
    }

    public function test_run_ssh_command_returns_process_exit_code(): void
    {
        $model = $this->dindModel(['deploy_strategy' => 'express']);
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        file_put_contents($this->homeRoot . '/alice/project/docker-compose.yml', "services: {}\n");

        $system = new class ($this->tmpRoot, $this->homeRoot) extends System {
            public function __construct(
                private string $engineRoot,
                private string $homesRoot,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->homesRoot;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): \Symfony\Component\Process\Process
            {
                return FakeProcess::ok();
            }
        };

        $runtime = (new ProjectAggregate($system, $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);
        $result = $runtime->app()->runSshCommand('echo hi');

        $this->assertSame(0, $result['exit_code']);
    }

    /** A command killed by the host backstop is a result, not an error. */
    public function test_a_shell_command_killed_by_the_host_backstop_reports_exit_124(): void
    {
        $runtime = $this->sshRuntime(function (string|array $cmd, int $timeout): Process {
            throw new ProcessTimedOutException(FakeProcess::of(137, "before\n", 'partial'), ProcessTimedOutException::TYPE_GENERAL);
        });

        $result = $runtime->runSshCommand('sleep 30', '/tmp', 1);

        $this->assertSame(['stdout' => "before\n", 'stderr' => 'partial', 'exit_code' => ShellOperations::SHELL_TIMED_OUT_EXIT], $result);
    }

    /**
     * The in-account `timeout` ends the command, so the host only waits longer than it as a backstop.
     */
    public function test_a_shell_command_is_timed_inside_the_account_before_the_host_gives_up(): void
    {
        $seen = [];
        $runtime = $this->sshRuntime(function (string|array $cmd, int $timeout) use (&$seen): Process {
            $seen = ['cmd' => $cmd, 'timeout' => $timeout];

            return FakeProcess::of(124, "before\n");
        });

        $result = $runtime->runSshCommand('sleep 30', '/tmp', 7);

        $this->assertSame(124, $result['exit_code']);
        $this->assertSame(
            ShellOperations::timedShellCommand(ShellOperations::composeShellCommand('sleep 30', '/tmp'), 7),
            $seen['cmd'][array_key_last($seen['cmd'])]
        );
        $this->assertGreaterThan(7, $seen['timeout']);
    }

    public function test_the_timed_shell_command_keeps_the_command_one_argument(): void
    {
        $this->assertSame(
            'exec timeout -k 5 3 bash -c ' . escapeshellarg("cd '/tmp' && echo 'a b' | wc -l"),
            ShellOperations::timedShellCommand("cd '/tmp' && echo 'a b' | wc -l", 3)
        );
    }

    /**
     * @param \Closure(string|list<string>, int): Process $run
     */
    private function sshRuntime(\Closure $run): Dind
    {
        file_put_contents($this->tmpRoot . '/users/alice/docker-compose.yml', "services:\n  dind:\n    image: test\n");
        $system = new class ($this->tmpRoot, $this->homeRoot, $run) extends System {
            public function __construct(
                private string $engineRoot,
                private string $homesRoot,
                private \Closure $run,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->homesRoot;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return ($this->run)($cmd, $timeout);
            }
        };

        $runtime = (new ProjectAggregate($system, $this->dindModel()))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }

    private function dind(ModelsUser $model): Dind
    {
        $runtime = (new ProjectAggregate($this->recordingSystem(), $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function dindModel(array $details = []): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(array_merge(['template' => 'dind', 'UID' => 1000, 'GID' => 1000], $details));

        return $model;
    }

    private function recordingSystem(): System
    {
        $executed = &$this->executed;
        $volumes = &$this->volumes;

        return new class ($this->tmpRoot, $this->homeRoot, $executed, $volumes) extends System {
            /** @param list<string|list<string>> $executed */
            public function __construct(
                private string $engineRoot,
                private string $homesRoot,
                private array &$executed,
                private string &$volumes,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->homesRoot;
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->executed[] = $cmd;

                return is_array($cmd) && LocalRoot::action($cmd) === 'account-docker.listVolumes' ? $this->volumes : '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): \Symfony\Component\Process\Process
            {
                $this->executed[] = $cmd;
                // Answer `test -e` from the fixture tree, so an absent certificate reads as absent.
                if (is_array($cmd) && ($cmd[0] ?? null) === 'test' && ($cmd[1] ?? null) === '-e') {
                    return file_exists((string) ($cmd[2] ?? '')) ? FakeProcess::ok() : FakeProcess::failed();
                }

                return is_array($cmd) ? ($this->answered($cmd) ?? FakeProcess::forCommand($cmd)) : FakeProcess::forCommand($cmd);
            }

            /**
             * Answers container lookups by Compose label and path probes from the fixture tree.
             *
             * @param  list<string>  $cmd
             */
            private function answered(array $cmd): ?\Symfony\Component\Process\Process
            {
                $values = LocalRoot::values($cmd);

                return match (LocalRoot::action($cmd)) {
                    'docker.containerNamed', 'docker.containerNamedWithLabel' => ($values[0] ?? null) === 'alice' ? FakeProcess::ok("alice\n") : FakeProcess::ok(),
                    'files.existingRealPaths' => FakeProcess::ok(implode("\n", array_map(static fn (string $path): string => realpath($path) ?: $path, $values))."\n"),
                    'files.isFile' => is_file($values[0] ?? '') ? FakeProcess::ok() : FakeProcess::failed(),
                    'files.isDirectory' => is_dir($values[0] ?? '') ? FakeProcess::ok() : FakeProcess::failed(),
                    'files.exists' => file_exists($values[0] ?? '') ? FakeProcess::ok() : FakeProcess::failed(),
                    default => null,
                };
            }

            public function filesystem(): Filesystem
            {
                return new Filesystem($this);
            }
        };
    }

    private function flattenExecuted(): string
    {
        $parts = [];
        foreach ($this->executed as $cmd) {
            $parts[] = is_array($cmd) ? implode(' ', $cmd) : $cmd;
        }

        return implode("\n", $parts);
    }

    /** @return list<list<string>> each `compose … down` run, from `down` on */
    private function composeDowns(): array
    {
        $downs = [];
        foreach ($this->executed as $cmd) {
            $subcommand = is_array($cmd) ? AccountStack::subcommand($cmd) : [];
            if (($subcommand[0] ?? null) === 'down') {
                $downs[] = $subcommand;
            }
        }

        return $downs;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
