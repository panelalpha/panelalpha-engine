<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\Runtime;
use App\System\Services\Exim;
use ArrayObject;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\EximSenderAcl;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The relay keys a project's domains by the address its account container sends from. The map follows each change of a
 * project's domains, suspension and container at once, not at the next every-minute rebuild.
 */
class EximSenderMapLifecycleTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    /** @var ArrayObject<string, string> container name => its address on the tenant network */
    private ArrayObject $containers;

    private System $system;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->tmpRoot = sys_get_temp_dir() . '/pa-exim-lifecycle-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/config/exim', 0777, true);
        $this->containers = new ArrayObject();
        $this->system = $this->system();
        $this->app->instance(System::class, $this->system);
        Setting::set('default_ipv4', TestNetwork::public(10));
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        exec('rm -rf ' . escapeshellarg($this->tmpRoot));
        parent::tearDown();
    }

    public function test_a_deleted_domain_is_no_sender_once_it_is_deleted(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $alt = $this->makeMainDomain($alice, 'alt.example');
        $this->containers['alice'] = TestNetwork::container(17);
        $this->fullRebuild();
        $this->assertStringContainsString('alt.example', $this->map());

        $alt->delete();

        $this->assertStringNotContainsString('alt.example', $this->map());
        $this->assertStringContainsString(TestNetwork::container(17) . "/domains shop.example\n", $this->map());
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($this->map(), TestNetwork::container(17), 'probe@alt.example', 'probe@alt.example'));
    }

    public function test_an_added_domain_and_alias_are_senders_once_stored(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'shop.example');
        $this->containers['alice'] = TestNetwork::container(17);
        $this->fullRebuild();

        $added = $this->makeMainDomain($alice, 'new.example');
        $added->addAlias('www.new.example');
        $added->save();

        $this->assertStringContainsString(TestNetwork::container(17) . "/domains new.example : www.new.example : shop.example\n", $this->map());
    }

    /** Docker hands a freed address to the next container: the map named the deleted project's domains at it. */
    public function test_a_freed_address_names_only_the_project_that_holds_it_now(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'alice.example');
        $this->containers['alice'] = TestNetwork::container(11);
        $this->fullRebuild();
        $bob = $this->makeUser('bob');
        $this->makeMainDomain($bob, 'bob.example');

        unset($this->containers['alice']);
        $this->containers['bob'] = TestNetwork::container(11);
        $this->system->exim()->refreshSenderMapAfterChangeOf('bob');

        $this->assertStringNotContainsString('alice.example', $this->map());
        $this->assertStringContainsString(TestNetwork::container(11) . "/domains bob.example\n", $this->map());
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($this->map(), TestNetwork::container(11), 'stolen@alice.example', 'stolen@alice.example'));
    }

    public function test_a_removed_container_takes_its_lines_with_it(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'alice.example');
        $this->containers['alice'] = TestNetwork::container(11);
        $this->fullRebuild();

        unset($this->containers['alice']);
        $this->system->exim()->refreshSenderMapAfterChangeOf('alice');

        $this->assertStringNotContainsString(TestNetwork::container(11), $this->map());
    }

    /** A started project's first mail was deferred, or left as the server's name, until the next rebuild. */
    public function test_a_started_project_sends_from_its_domains_at_once_and_a_stopped_one_from_none(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'alice.example');
        $this->fullRebuild();
        $this->assertStringNotContainsString('alice.example', $this->map());
        $runtime = Mockery::mock(Runtime::class);
        $runtime->shouldReceive('start')->once()->andReturnUsing(function (): void {
            $this->containers['alice'] = TestNetwork::container(12);
        });
        $runtime->shouldReceive('awaitReady')->once();
        $runtime->shouldReceive('stop')->once()->andReturnUsing(function (): void {
            unset($this->containers['alice']);
        });
        $project = $this->projectOn($alice, $runtime);

        $project->start();

        $this->assertStringContainsString(TestNetwork::container(12) . "/domains alice.example\n", $this->map());

        $project->stop();

        $this->assertStringNotContainsString(TestNetwork::container(12), $this->map());
    }

    public function test_a_suspended_project_sends_from_none_of_its_domains_until_unsuspended(): void
    {
        $alice = $this->makeUser('alice');
        $this->makeMainDomain($alice, 'alice.example');
        $this->containers['alice'] = TestNetwork::container(17);
        $this->fullRebuild();
        $site = TestNetwork::container(17);

        $alice->status = 'suspended';
        $alice->save();

        $this->assertStringContainsString("{$site} project\n", $this->map());
        $this->assertStringNotContainsString('alice.example', $this->map());
        $this->assertSame(EximSenderAcl::DENY, EximSenderAcl::verdict($this->map(), $site, 'cron@alice.example', 'cron@alice.example'));

        $alice->status = 'active';
        $alice->save();

        $this->assertSame(EximSenderAcl::ACCEPT, EximSenderAcl::verdict($this->map(), $site, 'cron@alice.example', 'cron@alice.example'));
    }

    /** Guard: without a full rebuild's addresses to reuse, a change asks Docker about nothing and leaves the map to it. */
    public function test_a_change_before_any_full_rebuild_writes_nothing(): void
    {
        $alice = $this->makeUser('alice');
        $this->containers['alice'] = TestNetwork::container(17);

        $this->makeMainDomain($alice, 'alice.example');

        $this->assertFileDoesNotExist($this->mapPath());
    }

    private function fullRebuild(): void
    {
        $this->system->exim()->refreshSenderMap();
    }

    private function mapPath(): string
    {
        return $this->tmpRoot . '/' . Exim::SENDER_MAP_DIR . '/' . Exim::SENDER_MAP_FILE;
    }

    private function map(): string
    {
        return (string) file_get_contents($this->mapPath());
    }

    private function projectOn(User $user, Runtime $runtime): Project
    {
        $project = new Project($this->system, $user);
        (new \ReflectionProperty(Project::class, 'runtime'))->setValue($project, $runtime);

        return $project;
    }

    /** A host whose `docker inspect` reports the containers as they are when asked, and whose files are local. */
    private function system(): System
    {
        return new class ($this->tmpRoot, $this->containers) extends System {
            /** @param ArrayObject<string, string> $containers */
            public function __construct(private string $engineRoot, private ArrayObject $containers)
            {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function composeFilePath(): string
            {
                return $this->engineRoot . '/docker-compose.yml';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = (array) $cmd;
                $account = (string) end($argv);
                $networks = isset($this->containers[$account])
                    ? (string) json_encode(['pash-tenants' => ['IPAddress' => $this->containers[$account], 'IPPrefixLen' => 16]])
                    : null;

                return new class ($networks) extends Process {
                    public function __construct(private ?string $networks)
                    {
                        parent::__construct(['true']);
                    }

                    public function getOutput(): string
                    {
                        return $this->networks ?? '';
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }

                    public function getExitCode(): ?int
                    {
                        return $this->networks === null ? 1 : 0;
                    }
                };
            }

            public function filesystem(): Filesystem
            {
                return new class ($this) extends Filesystem {
                    public function fileGetContents(string $path): string
                    {
                        $contents = @file_get_contents($path);
                        if ($contents === false) {
                            throw new \RuntimeException("Cannot read {$path}");
                        }

                        return $contents;
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }

                    public function makeDirWithParents(string $target, ?string $chown = null): void
                    {
                        if (! is_dir($target)) {
                            mkdir($target, 0777, true);
                        }
                    }

                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        file_put_contents($path . '.tmp-staged', $contents);
                        rename($path . '.tmp-staged', $path);
                    }
                };
            }
        };
    }
}
