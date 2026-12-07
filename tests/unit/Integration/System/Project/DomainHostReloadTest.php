<?php

namespace Tests\Integration\System\Project;

use App\Exceptions\DockerErrorException;
use App\Integrations\Statistics\Statistics;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\WebserverInterface;
use Tests\Integration\Integrations\Statistics\FakeStatistics;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The vhost a deploy writes is on disk before the host webserver is asked to reload it, so a proxy that is down
 * must not fail the deploy: it picks the config up when it comes back. A deploy that answered `service
 * "sites-http" is not running` was reported as a failed app deploy ("Install, build or crash") although nothing
 * was wrong with the application, and the app was never started, because publishDomain() runs before
 * startApplication().
 */
class DomainHostReloadTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_create_does_not_fail_when_the_webserver_container_is_down(): void
    {
        $recorder = $this->recorder();
        [$project, $domainModel, $tmpRoot] = $this->fixture(
            new DockerErrorException('service "sites-http" is not running'),
            $recorder,
        );

        try {
            $project->domain($domainModel)->create();

            $this->assertSame([false], $recorder->scheduled, 'the reload was dropped instead of being deferred');
        } finally {
            $this->removeTree($tmpRoot);
        }
    }

    /** The healthy path keeps reloading straight away and queues nothing. */
    public function test_create_reloads_the_webserver_when_it_is_up(): void
    {
        $recorder = $this->recorder();
        [$project, $domainModel, $tmpRoot] = $this->fixture(null, $recorder);

        try {
            $project->domain($domainModel)->create();

            $this->assertSame([], $recorder->scheduled);
            $this->assertSame(1, $recorder->reloads);
        } finally {
            $this->removeTree($tmpRoot);
        }
    }

    /** Only the down-container shape is deferred: any other reload failure still fails the create. */
    public function test_create_still_fails_on_any_other_reload_error(): void
    {
        $recorder = $this->recorder();
        [$project, $domainModel, $tmpRoot] = $this->fixture(
            new DockerErrorException('Error response from daemon: No such container'),
            $recorder,
        );

        try {
            $this->expectException(DockerErrorException::class);
            $project->domain($domainModel)->create();
        } finally {
            $this->assertSame([], $recorder->scheduled);
            $this->removeTree($tmpRoot);
        }
    }

    /** What the deferral asked the host for: one entry per queued reload, and how many reloads reached the driver. */
    private function recorder(): object
    {
        return new class
        {
            /** @var list<bool> */
            public array $scheduled = [];

            public int $reloads = 0;
        };
    }

    /**
     * @param  \Throwable|null  $reloadThrows  what the driver's reload() throws, or null when it succeeds
     * @return array{0: Project, 1: DomainModel, 2: string}
     */
    private function fixture(?\Throwable $reloadThrows, object $recorder): array
    {
        $this->app->instance(Statistics::class, new FakeStatistics);

        $user = $this->createStub(ModelsUser::class);
        $user->method('__get')->willReturnCallback(
            static fn (string $key): mixed => $key === 'username' ? 'alice' : null
        );
        $user->method('getUid')->willReturn(1000);
        $user->method('getGid')->willReturn(1000);
        $user->method('linuxIds')->willReturn([1000, 1000]);
        $user->method('hasGitProject')->willReturn(false);
        $user->method('getTemplate')->willReturn('dind');

        $domainModel = new DomainModel;
        $domainModel->domain = 'app.example.test';
        $domainModel->details = [
            'ssl_disabled' => true,
            'document_root' => '/public_html',
            'aliases' => ['www.app.example.test'],
        ];

        $driver = $this->createStub(WebserverInterface::class);
        $driver->method('addDomain');
        $driver->method('deleteDomainConfig');
        $driver->method('deleteDomainLogsDir');
        $driver->method('reload')->willReturnCallback(function () use ($reloadThrows, $recorder): void {
            $recorder->reloads++;
            if ($reloadThrows !== null) {
                throw $reloadThrows;
            }
        });

        $tmpRoot = sys_get_temp_dir().'/pa-domain-host-reload-'.bin2hex(random_bytes(4));
        $home = $tmpRoot.'/home/alice';
        mkdir($home.'/public_html', 0777, true);

        $system = new class($tmpRoot, $home, $driver, $recorder) extends System
        {
            public function __construct(
                private string $engineRoot,
                private string $aliceHome,
                private WebserverInterface $driver,
                private object $recorder,
            ) {}

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return dirname($this->aliceHome);
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->aliceHome;
            }

            public function webserver(): Webserver
            {
                $driver = $this->driver;
                $recorder = $this->recorder;

                return new class($driver, $recorder) extends Webserver
                {
                    public function __construct(
                        private WebserverInterface $driver,
                        private object $recorder,
                    ) {}

                    public function driver(?string $slug = null): WebserverInterface
                    {
                        return $this->driver;
                    }

                    public function getCurrentWebserver(): string
                    {
                        return 'nginx-proxy';
                    }

                    /** No shared PHP server or edge here: the front's driver is the only one a domain reaches. */
                    public function phpServerDriver(): ?WebserverInterface
                    {
                        return null;
                    }

                    public function internalProxyDriver(): ?NginxProxy
                    {
                        return null;
                    }

                    /** Queued on the host in production; here it only records that the deferral asked for it. */
                    public function scheduleWebserverReloadInBackground(bool $rebindIpListeners = false): void
                    {
                        $this->recorder->scheduled[] = $rebindIpListeners;
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function __construct(private object $outer) {}

                    public function isDir(string $target): bool
                    {
                        return is_dir($target);
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }

                    public function makeDirFromTemplate(
                        string $dir,
                        string $templateDir,
                        array $templateVars,
                        ?string $chown = null,
                        ?string $chmod = null,
                        array $exclude = [],
                    ): void {
                        if (! is_dir($dir)) {
                            mkdir($dir, 0777, true);
                        }
                    }
                };
            }
        };

        return [new Project($system, $user), $domainModel, $tmpRoot];
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            is_dir($path) ? $this->removeTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
