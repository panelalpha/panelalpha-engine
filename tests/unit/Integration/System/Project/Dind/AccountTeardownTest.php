<?php

namespace Tests\Integration\System\Project\Dind;

use App\Exceptions\DockerErrorException;
use App\Lib\Deploy\Dind\DindAccountStorage;
use App\Lib\Deploy\Engine\ContainerEngine;
use App\Lib\Deploy\Engine\EngineAccount;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem as SystemFilesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\AccountTeardown;
use App\System\Project\Dind\ShellOperations;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;
use Tests\Support\AccountStack;

/**
 * Deleting a DinD account asks nothing of its own daemon: its account container goes first
 * ({@see Dind::remove()}), and everything the account ran, pulled or stored goes with its ~/docker.
 * An aborted deploy still prunes its build cache there.
 */
class AccountTeardownTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var list<array{0: string, 1: list<string>}> */
    private array $asked = [];

    /** @var list<string> every root broker action asked for, in order */
    private array $order = [];

    public function test_deleting_a_running_account_runs_nothing_inside_it(): void
    {
        Log::spy();
        $dind = $this->teardownOf(outerStackExists: true, running: true);
        $dind->shouldNotReceive('innerDocker');
        $dind->shouldNotReceive('userAppComposeCommand');

        (new AccountTeardown($dind))->delete();

        $this->assertSame([], $this->asked);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_deleting_a_stopped_account_logs_nothing(): void
    {
        Log::spy();
        $dind = $this->teardownOf(outerStackExists: false, running: false);

        (new AccountTeardown($dind))->delete();

        $this->assertSame([], $this->asked);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_account_container_goes_before_what_it_leaves_on_the_host(): void
    {
        $dind = $this->teardownOf(outerStackExists: true, running: true);

        $dind->remove();

        $this->assertSame(
            ['compose.downWithVolumes', 'host.removeAccountDockerStore', 'host.removeAccountDockerFiles'],
            array_values(array_filter($this->order, static fn (string $action): bool => in_array(
                $action,
                ['compose.downWithVolumes', 'host.removeAccountDockerStore', 'host.removeAccountDockerFiles'],
                true
            )))
        );
    }

    public function test_what_it_leaves_on_the_host_goes_even_when_the_container_could_not(): void
    {
        $dind = $this->teardownOf(outerStackExists: true, running: true, downFails: true);

        try {
            $dind->remove();
            $this->fail('the failed compose down is the delete\'s to handle');
        } catch (\RuntimeException $e) {
            $this->assertSame('compose down failed', $e->getMessage());
        }

        $this->assertContains('host.removeAccountDockerFiles', $this->order);
    }

    /** An aborted deploy takes only the build cache: the images and volumes may be the live version's. */
    public function test_aborting_a_deploy_prunes_only_the_build_cache(): void
    {
        $dind = $this->teardownOf(outerStackExists: true, running: true);

        (new AccountTeardown($dind))->abortRunningDeploy(stopInnerDocker: false);

        $this->assertSame([['account-docker.pruneBuildCache', ['alice']]], $this->asked);
    }

    private function teardownOf(bool $outerStackExists, bool $running, bool $downFails = false): Dind&MockInterface
    {
        $filesystem = Mockery::mock(SystemFilesystem::class);
        $filesystem->shouldReceive('fileExists')->andReturn(false);
        $system = Mockery::mock(System::class);
        $system->shouldReceive('homesDirPath')->andReturn('/home');
        $system->shouldReceive('projectDirPath')->andReturn('/opt/panelalpha/shared-hosting/users/alice');
        $system->shouldReceive('filesystem')->andReturn($filesystem);
        $system->shouldReceive('exec')->andReturnUsing(function (string|array $cmd) use ($running): string {
            $action = (string) LocalRoot::action((array) $cmd);
            $this->order[] = $action;
            if ($action === 'compose.runningServices') {
                return $running ? "dind\n" : '';
            }
            if (str_starts_with($action, 'account-docker.')) {
                $this->asked[] = [$action, LocalRoot::values((array) $cmd)];
                if (! $running) {
                    throw new DockerErrorException('container alice is not running');
                }
            }

            return '';
        });
        $system->shouldReceive('runProcess')->andReturnUsing(function (array $cmd) use ($downFails): Process {
            $action = (string) LocalRoot::action($cmd);
            $this->order[] = $action;
            if ($downFails && $action === 'compose.downWithVolumes') {
                throw new \RuntimeException('compose down failed');
            }

            return new Process(['true']);
        });

        $engine = Mockery::mock(ContainerEngine::class);
        $engine->shouldReceive('storage')->andReturn(new DindAccountStorage());
        $owner = Mockery::mock(ModelsUser::class);
        $owner->shouldReceive('getChownString')->andReturn('1000:1000');

        $dir = sys_get_temp_dir() . '/teardown-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $compose = "{$dir}/docker-compose.yml";
        if ($outerStackExists) {
            touch($compose);
        }
        $this->beforeApplicationDestroyed(static function () use ($dir, $compose): void {
            @unlink($compose);
            @rmdir($dir);
        });

        // exists() and isRunning() are the real ones.
        $dind = Mockery::mock(Dind::class)->makePartial();
        $dind->shouldReceive('username')->andReturn('alice');
        $dind->shouldReceive('composeFilePath')->andReturn($compose);
        $dind->shouldReceive('system')->andReturn($system);
        $dind->shouldReceive('engine')->andReturn($engine);
        $dind->shouldReceive('userModel')->andReturn($owner);
        $dind->shouldReceive('userAppComposeFilePath')->andReturn('/home/alice/project/docker-compose.panelalpha.yml');
        $dind->shouldReceive('userAppExistingComposeFilePath')->andReturnNull();
        $dind->shouldReceive('userAppCompose')->andReturn(AccountStack::compose('alice'));
        $dind->shouldReceive('engineAccount')->andReturn(new EngineAccount('alice', '/home/alice', '1000:1000'));
        $shell = new ShellOperations($dind);
        $dind->shouldReceive('shell')->andReturn($shell);

        return $dind;
    }
}
