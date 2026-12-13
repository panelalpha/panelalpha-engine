<?php

namespace Tests\Integration\System;

use App\Exceptions\WebserverConfigRejectedException;
use App\System;
use App\System as EngineSystem;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * `/etc/init.d/nginx reload` only signals the master, which refuses a config it cannot load and keeps the
 * one it has while the reload exits 0. An nginx reload runs `nginx -t` first and is not sent on a refusal.
 */
class NginxReloadRefusedConfigTest extends TestCase
{
    private const EMERG = 'nginx: [emerg] too long parameter, probably missing terminating """ character in /etc/nginx/conf.d/a.test.conf:27'
        ."\nnginx: configuration file /etc/nginx/nginx.conf test failed";

    public function test_a_config_nginx_refuses_is_not_reloaded_and_the_reload_fails(): void
    {
        Log::spy();
        $host = $this->host('echo '.escapeshellarg(self::EMERG).' >&2; exit 1');

        try {
            $this->proxy($host)->reloadRouting();
            $this->fail('the reload must fail');
        } catch (WebserverConfigRejectedException $e) {
            $this->assertStringNotContainsString('a.test', $e->getMessage(), 'nginx names other accounts\' files');
        }

        $this->assertSame(['compose.nginxConfigTest'], $host->onHost);
        $this->assertSame([], $host->execs, 'no reload may be sent');
        Log::shouldHaveReceived('error')->once();
    }

    public function test_the_internal_proxy_is_tested_in_its_own_container(): void
    {
        $host = $this->host('echo '.escapeshellarg(self::EMERG).' >&2; exit 1');

        $this->expectException(WebserverConfigRejectedException::class);
        try {
            $this->proxy($host, internal: true)->reload();
        } finally {
            $this->assertSame(['compose.proxyNginxConfigTest'], $host->onHost);
            $this->assertSame([], $host->execs);
        }
    }

    public function test_the_classic_nginx_front_is_tested_too(): void
    {
        $host = $this->host('echo '.escapeshellarg(self::EMERG).' >&2; exit 1');

        $this->expectException(WebserverConfigRejectedException::class);
        (new Nginx($host))->reload();
    }

    public function test_a_config_nginx_accepts_is_reloaded(): void
    {
        $host = $this->host('echo "nginx: configuration file /etc/nginx/nginx.conf test is successful" >&2; exit 0');

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['compose.nginxConfigTest'], $host->onHost);
        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    /** A container that cannot be asked is not a refused config: the reload goes out and fails or defers as it otherwise would. */
    public function test_a_test_that_cannot_run_does_not_refuse(): void
    {
        $host = $this->host('echo "service \"sites-http\" is not running" >&2; exit 1');

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    private function proxy(EngineSystem $host, bool $internal = false): NginxProxy
    {
        $proxy = new class($host) extends NginxProxy
        {
            protected function pauseBeforeRecheck(): void {}

            public function listenersMatchConfig(): bool
            {
                return true;
            }
        };

        return $internal ? $proxy->internal() : $proxy;
    }

    /** A host whose config test answers with $configTest; every broker action is recorded, nothing is run. */
    private function host(string $configTest): EngineSystem
    {
        return new class($configTest) extends System
        {
            /** @var list<string> */
            public array $onHost = [];

            /** @var list<string> */
            public array $execs = [];

            public function __construct(private string $configTest) {}

            public function composeFilePath(): string
            {
                return '/opt/panelalpha/shared-hosting/docker-compose.yml';
            }

            public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->onHost[] = (string) LocalRoot::action(is_array($cmd) ? array_values($cmd) : []);
                $process = Process::fromShellCommandline($this->configTest);
                $process->run();

                return $process;
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->execs[] = (string) LocalRoot::action(is_array($cmd) ? array_values($cmd) : []);

                return '';
            }

            public function webserver(): Webserver
            {
                return new Webserver($this);
            }
        };
    }
}
