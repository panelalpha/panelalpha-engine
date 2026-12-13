<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\Models\Domain;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Services\Webserver;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tests\Support\HostCommand;
use Tests\Support\LocalRoot;

class PhpHostingRuntimeTest extends TestCase
{
    private string $tmpRoot;

    private mixed $previousFacadeApp = null;

    private ?Container $previousContainer = null;

    /**
     * The template copy lists files through the File facade, and the crontab rewrite takes CrontabLock, which reads
     * its wait from config and locks through the Cache facade; nothing else is booted.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/pa-php-hosting-rt-' . bin2hex(random_bytes(4));
        $this->seedMinimalTemplate($this->tmpRoot);
        $this->setCurrentWebserver('nginx');
        $this->previousFacadeApp = Facade::getFacadeApplication();
        $this->previousContainer = Container::getInstance();
        $app = new Container();
        $app->instance('files', new Filesystem());
        $app->instance('config', new ConfigRepository([
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        ]));
        $app->instance('cache', new CacheManager($app));
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    protected function tearDown(): void
    {
        $this->setCurrentWebserver(null);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApp);
        Container::setInstance($this->previousContainer);
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_materialize_and_start_create_compose_and_bring_project_up(): void
    {
        $model = $this->userModel('alice');
        $system = $this->recordingSystem($this->tmpRoot);
        $project = $this->phpHosting($system, $model);

        $this->assertFalse($project->exists());

        $project->materialize();
        $project->start();
        $project->awaitReady();

        $this->assertTrue($project->exists());
        $this->assertFileExists($project->composeFilePath());
        $this->assertContains('compose-up', $system->journal);
        $this->assertSame('php-hosting', $project->kind());
    }

    public function test_await_ready_waits_until_compose_lists_the_php_service_running(): void
    {
        $model = $this->userModel('frank');
        $system = $this->recordingSystem($this->tmpRoot);
        $system->runningServices = ['', "cron\n"];
        $project = $this->phpHosting($system, $model);

        $project->awaitReady(5, 0);

        $this->assertSame(['running-services', 'running-services', 'running-services'], $system->journal);
    }

    public function test_await_ready_fails_when_the_php_service_never_runs(): void
    {
        $model = $this->userModel('grace');
        $system = $this->recordingSystem($this->tmpRoot);
        $system->runningServices = ['', '', ''];
        $project = $this->phpHosting($system, $model);

        try {
            $project->awaitReady(3, 0);
            $this->fail('A php service that never ran was reported ready.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('The php service of grace is not running', $e->getMessage());
        }
        $this->assertCount(3, $system->journal);
    }

    public function test_prepare_user_app_from_sources_is_noop_for_php_hosting(): void
    {
        $model = $this->userModel('dave');
        $system = $this->recordingSystem($this->tmpRoot);
        $aggregate = new ProjectAggregate($system, $model);

        $this->assertInstanceOf(PhpHosting::class, $aggregate->runtime());

        $aggregate->prepareUserAppFromSources();

        $this->assertSame([], $system->journal);
    }

    public function test_remove_tears_down_compose_without_linux_home(): void
    {
        $model = $this->userModel('bob');
        $system = $this->recordingSystem($this->tmpRoot);
        $project = $this->phpHosting($system, $model);

        $home = $system->projectHomeDirPath('bob');
        $projectDir = $system->projectDirPath('bob');
        mkdir($home, 0777, true);
        mkdir($projectDir, 0777, true);
        file_put_contents($project->composeFilePath(), "services:\n  php:\n    image: test\n");

        $project->remove();

        $this->assertContains('compose-down', $system->journal);
        $this->assertTrue(is_dir($home));
    }

    public function test_start_stop_and_remove_outer_lifecycle(): void
    {
        $model = $this->userModel('carol');
        $system = $this->recordingSystem($this->tmpRoot);
        $project = $this->phpHosting($system, $model);

        $projectDir = $system->projectDirPath('carol');
        mkdir($projectDir, 0777, true);
        file_put_contents($project->composeFilePath(), "services:\n  php:\n    image: test\n");

        $project->start();
        $this->assertContains('compose-up', $system->journal);

        $project->stop();
        $this->assertContains('compose-down', $system->journal);

        $project->remove();
        $this->assertContains('compose-down', $system->journal);
    }

    /** The account joins pash-tenants, and its port is bound once it exists. */
    public function test_start_applies_the_tenant_network_firewall_around_compose_up(): void
    {
        $model = $this->userModel('erin');
        $system = $this->recordingSystem($this->tmpRoot);
        $project = $this->phpHosting($system, $model);
        mkdir($system->projectDirPath('erin'), 0777, true);
        file_put_contents($project->composeFilePath(), "services:\n  php:\n    image: test\n");

        $project->start();

        $this->assertSame(['tenant-firewall', 'compose-up', 'tenant-firewall'], $system->journal);
    }

    private function phpHosting(System $system, ModelsUser $model): PhpHosting
    {
        $runtime = (new ProjectAggregate($system, $model))->runtime();
        $this->assertInstanceOf(PhpHosting::class, $runtime);

        return $runtime;
    }

    private function userModel(string $username): ModelsUser
    {
        // No domains yet, without asking a database that is not there: getMainDomain() queries it.
        $model = new class extends ModelsUser {
            public function getMainDomain(): ?Domain
            {
                return null;
            }
        };
        $model->username = $username;
        $model->setDetails([
            'template' => 'default',
            'UID' => 1001,
            'GID' => 1001,
            'cpu_limit' => 1.0,
            'memory_limit' => 512,
        ]);
        $model->setRelation('domains', new \Illuminate\Database\Eloquent\Collection());

        return $model;
    }

    private function recordingSystem(string $engineRoot, bool $failOnComposeUp = false): System
    {
        return new class ($engineRoot, $failOnComposeUp) extends System {
            /** @var list<string> */
            public array $journal = [];

            /** @var list<string> what each compose ps of the running services answers, in turn; then php */
            public array $runningServices = [];

            public function __construct(
                private string $engineRoot,
                private bool $failOnComposeUp,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->engineRoot . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                if ($cmd === TenantNetwork::firewallArgv()) {
                    $this->journal[] = 'tenant-firewall';
                }
                $action = is_array($cmd) ? LocalRoot::action($cmd) : null;
                $values = $action === null ? [] : LocalRoot::values($cmd);
                if ($action === 'compose.runningServices') {
                    $this->journal[] = 'running-services';

                    return array_shift($this->runningServices) ?? "php\n";
                }
                if ($action === 'compose.up') {
                    $this->journal[] = 'compose-up';
                    if ($this->failOnComposeUp) {
                        throw new \Exception('compose up failed');
                    }
                }
                if (in_array($action, ['compose.down', 'compose.downWithVolumes'], true)) {
                    $this->journal[] = 'compose-down';
                }
                if ($action === 'files.makeDirectories' || $action === 'files.makeDirectory') {
                    $this->simulateMkdir($values);
                }
                if ($action === 'files.makeDirectoriesWithMode' || $action === 'files.makeDirectoryWithMode') {
                    $this->simulateMkdir(array_slice($values, 1));
                }
                if ($action === 'files.copy') {
                    [$source, $target] = $values;
                    if (!is_dir(dirname($target))) {
                        mkdir(dirname($target), 0777, true);
                    }
                    if (is_file($source)) {
                        copy($source, $target);
                    } elseif (is_dir($source)) {
                        if (!is_dir($target)) {
                            mkdir($target, 0777, true);
                        }
                    }
                }

                return '';
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): \Symfony\Component\Process\Process
            {
                if (is_array($cmd) && in_array(LocalRoot::action($cmd), ['compose.down', 'compose.downWithVolumes'], true)) {
                    $this->journal[] = 'compose-down';
                }

                return \Tests\Support\FakeProcess::ok();
            }

            public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): \Symfony\Component\Process\Process
            {
                return $this->runProcess($cmd, $env);
            }

            /** @param list<string> $paths */
            private function simulateMkdir(array $paths): void
            {
                foreach ($paths as $path) {
                    if (!is_dir($path)) {
                        mkdir($path, 0777, true);
                    }
                }
            }
        };
    }

    private function seedMinimalTemplate(string $engineRoot): void
    {
        $projectTemplate = $engineRoot . '/templates/user/default/project';
        mkdir($projectTemplate . '/entrypoint-init.d', 0777, true);
        mkdir($projectTemplate . '/crontabs', 0777, true);
        touch($projectTemplate . '/crontabs/www-data');
        mkdir($projectTemplate . '/php/8.3/fpm/pool.d', 0777, true);
        file_put_contents($projectTemplate . '/php/versions-available', "8.3\n");
        file_put_contents($projectTemplate . '/php/8.3/fpm/pool.d/www.conf', "; pool\n");
        file_put_contents($projectTemplate . '/Dockerfile-fpm', 'FROM scratch');
        file_put_contents($projectTemplate . '/docker-compose.yml-fpm', "services:\n  php:\n    image: test\n");
    }

    private function setCurrentWebserver(?string $webserver): void
    {
        $property = (new \ReflectionClass(Webserver::class))->getProperty('currentWebserver');
        $property->setValue(null, $webserver);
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
