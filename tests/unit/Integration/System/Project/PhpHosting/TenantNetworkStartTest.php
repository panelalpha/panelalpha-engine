<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A stopped PHP-hosting account the update left on pash-default-network
 * starts on pash-tenants: its compose file is renamed before `up`, which then
 * recreates the container, so it never joins the old network again.
 */
class TenantNetworkStartTest extends TestCase
{
    public const ACCOUNT_FILE = '/opt/panelalpha/shared-hosting/users/alice/docker-compose.yml';

    private const ACCOUNT_COMPOSE = "services:\n  php:\n    container_name: alice\n"
        . "networks: \n  default: \n    name: pash-default-network\n    external: true\n";

    /** @var list<string> */
    public array $events = [];

    /** @var array<string, string> */
    public array $files = [];

    /** @var list<string> networks the account container is on, in docker's view */
    public array $networks = [];

    public bool $hostHasTenantNetwork = true;

    /** Docker's error for the account's next `up`; it fails once. */
    public ?string $upFails = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = [self::ACCOUNT_FILE => self::ACCOUNT_COMPOSE];
    }

    public function test_a_stopped_account_on_the_old_network_starts_on_the_tenant_network(): void
    {
        $this->account()->start();

        $this->assertSame(
            ['firewall', 'network', 'write ' . self::ACCOUNT_FILE, 'up --force-recreate', 'firewall', 'reload proxy'],
            $this->events
        );
        $this->assertSame([TenantNetwork::NAME], $this->networks);
        $this->assertSame(TenantNetwork::composeOnTenantNetwork(self::ACCOUNT_COMPOSE), $this->files[self::ACCOUNT_FILE]);
        $this->assertStringNotContainsString(TenantNetwork::LEGACY_NAME, $this->files[self::ACCOUNT_FILE]);
    }

    public function test_a_failed_first_start_leaves_the_whole_move_to_the_next_one(): void
    {
        $this->upFails = 'no space left on device';
        try {
            $this->account()->start();
            $this->fail('The start should fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('no space left on device', $e->getMessage());
        }
        $this->assertSame(self::ACCOUNT_COMPOSE, $this->files[self::ACCOUNT_FILE]);
        $this->events = [];

        $this->account()->start();

        $this->assertContains('up --force-recreate', $this->events);
        $this->assertContains('reload proxy', $this->events);
        $this->assertSame([TenantNetwork::NAME], $this->networks);
    }

    public function test_an_account_already_moved_starts_unchanged(): void
    {
        $this->files[self::ACCOUNT_FILE] = TenantNetwork::composeOnTenantNetwork(self::ACCOUNT_COMPOSE);
        $before = $this->files;

        $this->account()->start();

        $this->assertSame(['firewall', 'up', 'firewall'], $this->events);
        $this->assertSame($before, $this->files);
        $this->assertSame([TenantNetwork::NAME], $this->networks);
    }

    public function test_a_host_without_the_tenant_network_starts_the_account_as_it_was(): void
    {
        $this->hostHasTenantNetwork = false;
        $before = $this->files;

        $this->account()->start();

        $this->assertSame(['firewall', 'network', 'up', 'firewall'], $this->events);
        $this->assertSame($before, $this->files);
        $this->assertSame([TenantNetwork::LEGACY_NAME], $this->networks);
    }

    private function account(): PhpHosting
    {
        $system = new class ($this) extends System {
            public function __construct(private TenantNetworkStartTest $test)
            {
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $argv = (array) $cmd;
                if ($argv === TenantNetwork::firewallArgv()) {
                    $this->test->events[] = 'firewall';

                    return '';
                }
                if (LocalRoot::action($argv) === 'compose.up' && LocalRoot::values($argv)[0] === TenantNetworkStartTest::ACCOUNT_FILE) {
                    $forced = in_array('force-recreate', LocalRoot::values($argv), true);
                    $this->test->events[] = $forced ? 'up --force-recreate' : 'up';
                    if ($this->test->upFails !== null) {
                        $error = $this->test->upFails;
                        $this->test->upFails = null;
                        throw new \RuntimeException($error);
                    }
                    $this->test->networks = [
                        str_contains($this->test->files[TenantNetworkStartTest::ACCOUNT_FILE], 'name: ' . TenantNetwork::NAME)
                            ? TenantNetwork::NAME
                            : TenantNetwork::LEGACY_NAME,
                    ];

                    return '';
                }
                throw new \LogicException('unexpected command: ' . implode(' ', $argv));
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if ((array) $cmd === TenantNetwork::idArgv()) {
                    $this->test->events[] = 'network';

                    return $this->test->hostHasTenantNetwork
                        ? FakeProcess::ok("4f1c0a\n")
                        : FakeProcess::failed('network pash-tenants not found');
                }
                throw new \LogicException('unexpected process: ' . implode(' ', (array) $cmd));
            }

            public function reloadWebserver(): bool
            {
                $this->test->events[] = 'reload proxy';

                return true;
            }

            public function filesystem(): Filesystem
            {
                return new class ($this, $this->test) extends Filesystem {
                    public function __construct(System $system, private TenantNetworkStartTest $test)
                    {
                        parent::__construct($system);
                    }

                    public function fileExists(string $path): bool
                    {
                        return isset($this->test->files[$path]);
                    }

                    public function fileGetContents(string $path): string
                    {
                        return $this->test->files[$path];
                    }

                    public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        $this->test->events[] = 'write ' . $path;
                        $this->test->files[$path] = $contents;
                    }
                };
            }
        };

        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'default']);

        return new class (new ProjectAggregate($system, $model), $system) extends PhpHosting {
            public function __construct(ProjectAggregate $project, private System $host)
            {
                parent::__construct($project);
            }

            public function system(): System
            {
                return $this->host;
            }

            public function username(): string
            {
                return 'alice';
            }

            public function composeFilePath(): string
            {
                return TenantNetworkStartTest::ACCOUNT_FILE;
            }
        };
    }
}
