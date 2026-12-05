<?php

namespace Tests\Integration\System;

use App\System;
use App\System as EngineSystem;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use Illuminate\Support\Facades\Log;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A fresh sites-http boots on the shipped wildcard config. Once the engine
 * renders `listen <ip>:80`, a reload cannot rebind (EADDRINUSE against its own
 * wildcard socket) and nginx keeps the old config, so no site added after it
 * is ever served. The reload has to notice and restart the container itself:
 * the restart it used to queue through `at` never ran on a host without `at`.
 */
class NginxProxyReloadAppliedTest extends TestCase
{
    private const WILDCARD = 'wildcard';
    private const BOUND = 'bound';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/nginx-proxy-reload-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/webserver-config/nginx-proxy', 0777, true);
        $address = TestNetwork::private(44);
        file_put_contents(
            $this->dir . '/webserver-config/nginx-proxy/nginx.conf',
            "http {\n    server {\n        listen {$address}:80 default_server;\n    }\n"
            . "    server {\n        listen {$address}:443 ssl default_server;\n    }\n}\n"
        );
        putenv('PA_ROOT_LOCAL_ROOTS=' . json_encode(['engine' => $this->dir], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        @unlink($this->dir . '/webserver-config/nginx-proxy/nginx.conf');
        @rmdir($this->dir . '/webserver-config/nginx-proxy');
        @rmdir($this->dir . '/webserver-config');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_a_reload_left_on_wildcard_sockets_restarts_the_container_directly(): void
    {
        Log::spy();
        $host = $this->host(self::WILDCARD, self::BOUND);

        $this->proxy($host)->reload();

        $this->assertSame(1, $host->restarts, 'the container has to be restarted once');
        $this->assertSame([], $host->queued, 'nothing may depend on `at` running a queued job');
        Log::shouldNotHaveReceived('error');
    }

    public function test_a_reload_that_applied_does_not_restart(): void
    {
        $host = $this->host(self::BOUND, self::BOUND);

        $this->proxy($host)->reload();

        $this->assertSame(0, $host->restarts);
        $this->assertSame([], $host->queued);
    }

    public function test_a_refused_restart_is_logged_and_the_reload_does_not_throw(): void
    {
        Log::spy();
        $host = $this->host(self::WILDCARD, self::WILDCARD, refuse: true);

        $this->proxy($host)->reload();

        $this->assertSame(0, $host->restarts);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_a_restart_that_still_does_not_bind_is_logged(): void
    {
        Log::spy();
        $host = $this->host(self::WILDCARD, self::WILDCARD);

        $this->proxy($host)->reload();

        $this->assertSame(1, $host->restarts);
        Log::shouldHaveReceived('error')->once();
    }

    /**
     * A routing reload never restarts the webserver, whatever the listener check says.
     */
    public function test_a_routing_reload_never_restarts_the_container(): void
    {
        Log::spy();
        $host = $this->host(self::WILDCARD, self::WILDCARD);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(0, $host->restarts);
        $this->assertSame([], $host->queued);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_routing_reload_that_applied_logs_nothing(): void
    {
        Log::spy();
        $host = $this->host(self::BOUND, self::BOUND);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(0, $host->restarts);
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    /**
     * sites-http runs on the host's network: /proc/net/tcp is the whole host's
     * table, so listeners this config never declared (a docker-proxy, another
     * webserver) must not read as "the reload did not apply".
     */
    public function test_an_unrelated_listener_on_the_host_is_not_a_mismatch(): void
    {
        $host = $this->host(self::BOUND, self::BOUND, extra: ['0100007F']);

        $this->assertTrue($this->proxy($host)->listenersMatchConfig());
    }

    /** The mismatch this exists for: the config moved off the wildcard and nginx stayed on it. */
    public function test_a_configured_address_that_is_not_bound_is_a_mismatch(): void
    {
        $host = $this->host(self::WILDCARD, self::WILDCARD, extra: ['0100007F']);

        $this->assertFalse($this->proxy($host)->listenersMatchConfig());
    }

    private function proxy(EngineSystem $host): NginxProxy
    {
        return new class ($host) extends NginxProxy {
            protected function pauseBeforeRecheck(): void
            {
            }
        };
    }

    /**
     * A host whose sites-http listens per $before until it is restarted, then per $after.
     *
     * @param list<string> $extra addresses of listeners the config never declared
     */
    private function host(string $before, string $after, bool $refuse = false, array $extra = []): EngineSystem
    {
        return new class ($this->dir, $before, $after, $refuse, $extra) extends System {
            public int $restarts = 0;
            /** @var list<bool> */
            public array $queued = [];

            public function __construct(
                private string $dir,
                private string $before,
                private string $after,
                private bool $refuse,
                private array $extra
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->dir;
            }

            public function composeFilePath(): string
            {
                return $this->dir . '/docker-compose.yml';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $argv = is_array($cmd) ? array_values($cmd) : [];
                if (LocalRoot::action($argv) === 'compose.openTcpSockets') {
                    return self::procNetTcp($this->restarts > 0 ? $this->after : $this->before, $this->extra);
                }
                $planned = LocalRoot::plain($argv);
                if (array_slice($planned, 0, 2) === ['cp', '--']) {
                    copy($planned[2], $planned[3]);
                }

                return '';
            }

            public function webserver(): Webserver
            {
                return new class ($this) extends Webserver {
                    public function __construct(private EngineSystem $host)
                    {
                        parent::__construct($host);
                    }

                    public function restartWebserverContainerFromHost(string $service = 'sites-http'): void
                    {
                        if ($this->host->refuse()) {
                            throw new \Exception('Refusing to restart sites-http');
                        }
                        $this->host->restarts++;
                    }

                    public function scheduleWebserverReloadInBackground(bool $rebindIpListeners = false): void
                    {
                        $this->host->queued[] = $rebindIpListeners;
                    }
                };
            }

            public function refuse(): bool
            {
                return $this->refuse;
            }

            private static function procNetTcp(string $state, array $extra = []): string
            {
                // Addresses are little-endian hex; ports 80 and 443 are 0050 and 01BB.
                $addr = $state === 'bound' ? strtoupper(bin2hex(strrev((string) inet_pton(TestNetwork::private(44))))) : '00000000';
                $line = '%4d: %s:%s 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 1 1 0 100 0 0 10 0';

                $out = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n"
                    . sprintf($line, 0, $addr, '0050') . "\n"
                    . sprintf($line, 1, $addr, '01BB') . "\n"
                    . sprintf($line, 2, '0100007F', '1F90') . "\n";
                foreach ($extra as $i => $address) {
                    $out .= sprintf($line, $i + 3, $address, '01BB') . "\n";
                }

                return $out;
            }
        };
    }
}
