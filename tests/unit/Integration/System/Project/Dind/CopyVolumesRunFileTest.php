<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Platform\Strategies;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use App\System\Project\Dind;
use App\System\Project\Dind\ContainerOperations;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Integration\System\Project\LocalHostSystem;

/**
 * A volume-prepare pass targets the hardened run file rather than
 * the client's own compose file once one exists: {@see CopyVolumes::prepareVolumes()}
 * reaches {@see Paths::composeStackIn()}, checked on a real temp filesystem
 * whose files the broker's own probes answer for. It makes no volume whose options reach past a tmpfs.
 */
class CopyVolumesRunFileTest extends TestCase
{
    private string $tmpRoot;

    private string $homeRoot;

    /** @var list<string> every command handed to System::exec() */
    private array $execLog = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/pa-copyvol-runfile-' . bin2hex(random_bytes(4));
        $this->homeRoot = $this->tmpRoot . '/home';
        $this->execLog = [];
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_prepare_volumes_targets_the_run_file_once_one_exists(): void
    {
        $dind = $this->dindProject('gabe', Strategies::COMPOSE);
        $appDir = $this->appDir('gabe');
        file_put_contents($appDir . '/docker-compose.yml', "services:\n  app:\n    build: .\n");
        file_put_contents($appDir . '/' . EngineArtifacts::RUN_COMPOSE, "services:\n  app:\n    image: hardened\n");

        $paths = new Paths($dind);
        // ContainerOperations is final, so it cannot be stubbed; prepareVolumes()
        // never calls it, and a real one on the same fake System runs nothing.
        $containers = new ContainerOperations($dind, $dind->shell());
        (new CopyVolumes($dind, $containers, $paths))->prepareVolumes();

        $this->assertNotEmpty($this->execLog, 'prepareVolumes() never ran anything');
        $line = implode(' | ', $this->execLog);
        // The argv is shell-escaped into a `su -c '...'` string by the time it
        // reaches System::exec(), so this checks for the run file's distinct
        // name -- 'docker-compose.yml' is not a substring of
        // 'docker-compose.panelalpha.yml' -- rather than parsing `-f` flags
        // out of an escaped string.
        $this->assertStringContainsString(
            EngineArtifacts::RUN_COMPOSE,
            $line,
            'prepareVolumes() must target the run file once one exists'
        );
    }

    public function test_volumes_whose_options_reach_the_account_container_are_not_made(): void
    {
        $dind = $this->dindProject('gabe', Strategies::DOCKERFILE);
        file_put_contents(
            $this->appDir('gabe') . '/' . EngineArtifacts::RUN_COMPOSE,
            "services:\n  app:\n    image: hardened\n    volumes: ['data:/data']\nvolumes:\n  data:\n    driver_opts:\n      type: tmpfs\n      o: rbind\n      device: /\n"
        );

        try {
            (new CopyVolumes($dind, new ContainerOperations($dind, $dind->shell()), new Paths($dind)))->prepareVolumes();
            $this->fail('a volume binding the account container\'s root was made');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'Failed to prepare volumes: the compose files reach what hosting does not allow (docker-compose.panelalpha.yml: volume data: driver_opts).',
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->execLog);
    }

    public function test_containers_whose_mounts_reach_the_account_container_are_not_made(): void
    {
        $dind = $this->dindProject('gabe', Strategies::DOCKERFILE);
        file_put_contents(
            $this->appDir('gabe') . '/' . EngineArtifacts::RUN_COMPOSE,
            "services:\n  app:\n    image: hardened\n    volumes: ['/var/run/docker.sock:/var/run/docker.sock']\n"
        );

        try {
            (new CopyVolumes($dind, new ContainerOperations($dind, $dind->shell()), new Paths($dind)))->prepareVolumes();
            $this->fail('a container binding the account\'s docker socket was made');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('volume /var/run/docker.sock:/var/run/docker.sock', $e->getMessage());
        }
        $this->assertSame([], $this->execLog);
    }

    public function test_a_pushed_tree_binding_its_checkout_by_its_full_path_gets_its_volumes(): void
    {
        $dind = $this->dindProject('gabe', Strategies::COMPOSE);
        $staged = $this->homeRoot . '/gabe/.incoming/project';
        mkdir($staged, 0777, true);
        file_put_contents(
            $staged . '/' . EngineArtifacts::RUN_COMPOSE,
            "services:\n  app:\n    image: hardened\n    volumes: ['/home/gabe/project/data:/data', '/home/gabe/.panelalpha/app:/app', 'db:/db']\nvolumes:\n  db: {}\n"
        );

        (new CopyVolumes($dind, new ContainerOperations($dind, $dind->shell()), new Paths($dind)))->prepareVolumes($staged);

        $this->assertStringContainsString('.incoming/project', implode(' | ', $this->execLog));
    }

    private function dindProject(string $username, string $strategy): Dind
    {
        $model = new ModelsUser();
        $model->username = $username;
        $model->setDetails([
            'template' => 'dind',
            'deploy_strategy' => $strategy,
            'UID' => 1000,
            'GID' => 1000,
        ]);

        mkdir($this->appDir($username), 0777, true);

        $runtime = (new Project($this->system(), $model))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return $runtime;
    }

    private function appDir(string $username): string
    {
        return $this->homeRoot . '/' . $username . '/project';
    }

    private function system(): System
    {
        $tmpRoot = $this->tmpRoot;
        $homeRoot = $this->homeRoot;
        $execLog = &$this->execLog;

        return new class ($tmpRoot, $homeRoot, $execLog) extends System {
            /** @param list<string> $execLog */
            public function __construct(
                private string $engineRoot,
                private string $homesRoot,
                private array &$execLog,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return dirname($this->homesRoot);
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->homesRoot . '/' . $username;
            }

            public function projectDirPath(string $username): string
            {
                return $this->engineRoot . '/users/' . $username;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return (new LocalHostSystem($this->engineRoot, $this->homesRoot))->runProcess($cmd, $env, $timeout);
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->execLog[] = is_array($cmd) ? implode(' ', $cmd) : $cmd;

                return '';
            }
        };
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            is_dir($full) ? $this->removeTree($full) : unlink($full);
        }
        rmdir($path);
    }
}
