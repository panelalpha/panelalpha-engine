<?php

namespace Tests\Integration\System\Project;

use App\Integrations\Statistics\Statistics;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use App\System\Services\Webserver;
use App\System\Services\Webserver\WebserverInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Process\Process;
use Tests\Integration\Integrations\Statistics\FakeStatistics;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A request that loaded a domain before a main domain rename or a delete removed its row: an alias or PHP version
 * change rebuilt its vhost and certificate afterwards, and a certificate order republished it, so the old name kept a
 * vhost (Apache's pointing at a certificate that was gone) and went on serving the site.
 */
class DomainRemovedMeanwhileTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> */
    private array $commands = [];

    private WebserverInterface&MockObject $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->driver = $this->createMock(WebserverInterface::class);
    }

    public function test_a_rebuild_of_a_row_removed_meanwhile_writes_no_vhost_or_certificate(): void
    {
        $this->driver->expects($this->never())->method('rebuildDomainConfig');

        $this->project()->domain($this->removedRow())->rebuild();

        $this->assertSame([], $this->commands, 'nothing is written for a name the project no longer has');
    }

    public function test_a_certificate_published_for_a_row_removed_meanwhile_renders_no_vhost(): void
    {
        $this->driver->expects($this->never())->method('rebuildDomainConfig');
        $this->driver->expects($this->never())->method('reload');

        $this->project()->domain($this->removedRow())->publishCertificateToHostWebserver();
    }

    public function test_a_certificate_of_a_stored_row_is_still_published(): void
    {
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $row = $this->makeMainDomain($user, 'old.example.test');
        $this->driver->expects($this->once())->method('rebuildDomainConfig');
        $this->driver->expects($this->once())->method('reload');

        $this->project()->domain($row)->publishCertificateToHostWebserver();
    }

    /**
     * A create that failed was cleaned up by a delete, which stopped at the first step that failed, before the
     * certificate the create wrote: the next attempt found the files left under the name.
     */
    public function test_a_failed_create_removes_its_certificate_when_the_cleanup_stops_early(): void
    {
        $this->app->instance(Statistics::class, new FakeStatistics());
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $row = $this->makeMainDomain($user, 'new.example.test');
        $this->driver->method('addDomain')->willThrowException(new \RuntimeException('the webserver refused the vhost'));
        $this->driver->expects($this->atLeastOnce())->method('deleteDomainConfig')->willThrowException(new \RuntimeException('the webserver refused the vhost'));

        $failed = false;
        try {
            $this->project()->domain($row)->create();
        } catch (\Exception) {
            $failed = true;
        }

        $this->assertTrue($failed, 'the create failed');

        $removed = array_filter($this->commands, static fn (string $command): bool => str_contains($command, 'files.removeIfExists')
            && str_contains($command, 'ssl-certs/new.example.test.crt'));
        $this->assertNotEmpty($removed, 'the certificate files of the failed create are removed');
    }

    /** The row as the earlier request loaded it: saved once, deleted since. */
    private function removedRow(): DomainModel
    {
        $user = $this->makeUser('alice', ['template' => 'wordpress'], 'old.example.test');
        $row = $this->makeMainDomain($user, 'old.example.test');
        $loaded = DomainModel::query()->findOrFail($row->id);
        DomainModel::query()->whereKey($row->id)->delete();

        return $loaded;
    }

    private function project(): Project
    {
        $user = $this->createStub(ModelsUser::class);
        $user->method('__get')->willReturnCallback(static fn (string $key): mixed => $key === 'username' ? 'alice' : null);
        $user->method('getTemplate')->willReturn('wordpress');
        $user->method('getUid')->willReturn(1000);
        $user->method('getGid')->willReturn(1000);
        $user->method('linuxIds')->willReturn([1000, 1000]);

        return new Project($this->system(), $user);
    }

    private function system(): System
    {
        $test = $this;

        return new class ($test, $this->driver) extends System {
            public function __construct(private readonly DomainRemovedMeanwhileTest $test, private readonly WebserverInterface $driver) {}

            public function engineDirPath(): string
            {
                return sys_get_temp_dir() . '/pa-removed-meanwhile';
            }

            public function webserver(): Webserver
            {
                return new class ($this->driver) extends Webserver {
                    public function __construct(private readonly WebserverInterface $driver) {}

                    public function phpServerDriver(): ?WebserverInterface
                    {
                        return null;
                    }

                    public function internalProxyDriver(): ?\App\System\Services\Webserver\NginxProxy
                    {
                        return null;
                    }

                    public function driver(?string $slug = null): WebserverInterface
                    {
                        return $this->driver;
                    }

                    public function getCurrentWebserver(): string
                    {
                        return 'nginx-proxy';
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->ran($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->test->ran($cmd);

                return FakeProcess::failed('no such file');
            }

            public function runProcessWithCallbacks(string|array $cmd, array $env = [], int $timeout = 600, ?callable $onStart = null, ?callable $onOutput = null, ?StepWatchdog $watchdog = null): Process
            {
                $this->test->ran($cmd);

                return FakeProcess::failed('no process is started in this test');
            }
        };
    }

    /** @param string|list<string> $cmd */
    public function ran(string|array $cmd): void
    {
        $this->commands[] = is_array($cmd) ? implode(' ', $cmd) : $cmd;
    }
}
