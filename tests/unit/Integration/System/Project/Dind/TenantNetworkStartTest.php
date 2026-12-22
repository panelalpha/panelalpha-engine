<?php

namespace Tests\Integration\System\Project\Dind;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\OuterLifecycle;
use App\System\Project\Dind\ShellOperations;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A stopped account the update left on pash-default-network starts on
 * pash-tenants: its compose file is renamed before `up`, so the account never
 * joins the old network, and its app is re-pinned to sites-db on the new one
 * once it is up, as the live move does.
 */
class TenantNetworkStartTest extends TestCase
{
    private const RUN_FILE = '/home/alice/project/docker-compose.panelalpha.yml';

    public const ACCOUNT_FILE = '/opt/panelalpha/shared-hosting/users/alice/docker-compose.yml';

    private const ACCOUNT_COMPOSE = "services:\n  dind:\n    volumes:\n"
        . "      - ./supervisord.conf:/etc/supervisor/supervisord.conf\n"
        . "networks:\n  default:\n    name: pash-default-network\n    external: true\n";

    /** @var list<string> */
    public array $events = [];

    /** @var array<string, string> */
    public array $files = [];

    /** @var list<string> networks the account container is on, in docker's view */
    public array $networks = [];

    public bool $hostHasTenantNetwork = true;

    public int $appUpExit = 0;

    /** Docker's error for the account's next `up`; it fails once. */
    public ?string $upFails = null;

    public bool $appStoppedByRequest = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['env.USERS_DB_HOST' => null, 'env.DIND_RUNTIME' => 'privileged']);
        $this->files = [
            self::RUN_FILE => "    extra_hosts:\n      - 'database-users.shared-hosting.palocal:" . TestNetwork::container2(3) . "'\n",
            self::ACCOUNT_FILE => self::ACCOUNT_COMPOSE,
        ];
    }

    public function test_a_stopped_account_on_the_old_network_starts_on_the_tenant_network(): void
    {
        (new OuterLifecycle($this->dind()))->up();

        $this->assertSame([
            'firewall',
            'network',
            'write ' . self::ACCOUNT_FILE,
            'up --force-recreate',
            'firewall',
            'write ' . self::RUN_FILE,
            'app up',
            'reload proxy',
        ], $this->events);
        $this->assertSame([TenantNetwork::NAME], $this->networks);
        $this->assertSame(TenantNetwork::composeOnTenantNetwork(self::ACCOUNT_COMPOSE), $this->files[self::ACCOUNT_FILE]);
        $this->assertStringContainsString('palocal:' . TestNetwork::container(2), $this->files[self::RUN_FILE]);
    }

    /** The repinned file is what the owner's next start uses; starting the account does not start the app. */
    public function test_an_app_its_owner_stopped_is_repinned_but_not_started(): void
    {
        $this->appStoppedByRequest = true;

        (new OuterLifecycle($this->dind()))->up();

        $this->assertNotContains('app up', $this->events);
        $this->assertContains('write ' . self::RUN_FILE, $this->events);
        $this->assertSame([TenantNetwork::NAME], $this->networks);
    }

    /** The account is on pash-tenants either way; an app that did not come back is a warning, not a failed start. */
    public function test_an_app_that_does_not_come_back_leaves_the_account_on_the_tenant_network(): void
    {
        Log::spy();
        $this->appUpExit = 1;

        (new OuterLifecycle($this->dind()))->up();

        $this->assertSame([TenantNetwork::NAME], $this->networks);
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => str_contains($message, 'did not come back up')
        );
    }

    public function test_a_recreated_account_on_the_old_network_is_moved_too(): void
    {
        (new OuterLifecycle($this->dind()))->recreate();

        $this->assertContains('write ' . self::ACCOUNT_FILE, $this->events);
        $this->assertContains('up --force-recreate', $this->events);
        $this->assertSame([TenantNetwork::NAME], $this->networks);
    }

    #[DataProvider('starts')]
    public function test_a_failed_first_start_leaves_the_whole_move_to_the_next_one(string $start): void
    {
        $this->upFails = 'no space left on device';
        $before = $this->files;
        try {
            (new OuterLifecycle($this->dind()))->{$start}();
            $this->fail('The start should fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('no space left on device', $e->getMessage());
        }
        $this->assertSame($before, $this->files);

        (new OuterLifecycle($this->dind()))->{$start}();

        $this->assertSame([TenantNetwork::NAME], $this->networks);
        $this->assertStringContainsString('palocal:' . TestNetwork::container(2), $this->files[self::RUN_FILE]);
        $this->assertContains('app up', $this->events);
    }

    /** @return iterable<string, array{string}> */
    public static function starts(): iterable
    {
        yield 'a start' => ['up'];
        yield 'a recreate' => ['recreate'];
    }

    public function test_a_moved_account_whose_start_fails_keeps_its_network(): void
    {
        $this->files[self::ACCOUNT_FILE] = TenantNetwork::composeOnTenantNetwork(self::ACCOUNT_COMPOSE);
        $before = $this->files;
        $this->upFails = 'no space left on device';

        try {
            (new OuterLifecycle($this->dind()))->up();
            $this->fail('The start should fail.');
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, $this->files);
    }

    public function test_an_account_already_moved_starts_unchanged(): void
    {
        $this->files[self::ACCOUNT_FILE] = TenantNetwork::composeOnTenantNetwork(self::ACCOUNT_COMPOSE);
        $before = $this->files;

        (new OuterLifecycle($this->dind()))->up();

        $this->assertSame(['firewall', 'up', 'firewall'], $this->events);
        $this->assertSame($before, $this->files);
        $this->assertSame([TenantNetwork::NAME], $this->networks);
    }

    public function test_a_host_without_the_tenant_network_starts_the_account_as_it_was(): void
    {
        $this->hostHasTenantNetwork = false;
        $before = $this->files;

        (new OuterLifecycle($this->dind()))->up();

        $this->assertSame(['firewall', 'network', 'up', 'firewall'], $this->events);
        $this->assertSame($before, $this->files);
        $this->assertSame([TenantNetwork::LEGACY_NAME], $this->networks);
    }

    private function dind(): Dind
    {
        $test = $this;
        $system = new class ($test) extends System {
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
                if ($argv === TenantNetwork::accountNetworksArgv('alice')) {
                    $out = [];
                    foreach ($this->test->networks as $name) {
                        $out[$name] = $name === TenantNetwork::NAME
                            ? ['IPAddress' => TestNetwork::add(TestNetwork::container(9), 128 * 256), 'IPPrefixLen' => 16]
                            : ['IPAddress' => TestNetwork::container2(9), 'IPPrefixLen' => 24];
                    }

                    return (string) json_encode($out);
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

                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        $this->filePutContents($path, $contents, $chown, $chmod);
                    }

                    public function isSymlink(string $path): bool
                    {
                        return false;
                    }
                };
            }
        };

        $user = $this->createStub(User::class);
        $user->method('getChownString')->willReturn('1001:1001');
        $user->method('isAppStoppedByRequest')->willReturn($this->appStoppedByRequest);

        $dind = $this->createStub(Dind::class);
        $dind->method('username')->willReturn('alice');
        $dind->method('composeFilePath')->willReturn(self::ACCOUNT_FILE);
        $dind->method('system')->willReturn($system);
        $dind->method('userModel')->willReturn($user);
        $dind->method('userAppComposeFiles')->willReturn([self::RUN_FILE]);
        $dind->method('shell')->willReturn(new ShellOperations($dind));
        $dind->method('projectAction')->willReturnCallback(function (string $action) use ($test): array {
            $test->events[] = 'app ' . $action;

            return ['stdout' => '', 'stderr' => $test->appUpExit ? 'boom' : '', 'exit_code' => $test->appUpExit];
        });

        return $dind;
    }
}
