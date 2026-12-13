<?php

namespace Tests\Integration\System;

use App\Exceptions\WebserverConfigRejectedException;
use App\Models\Domain;
use App\System as EngineSystem;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A vhost nginx stops at whose domain is no longer stored, such as one left by a domain created and deleted a second
 * apart, is removed and the test repeated, once for each such vhost, so no reload on the host stays refused.
 */
class NginxStrayVhostRemovedTest extends TestCase
{
    use InMemoryDatabase;

    private const PASSES = 'nginx: configuration file /etc/nginx/nginx.conf test is successful';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->makeMainDomain($this->makeUser('other', [], 'other.example.test'), 'other.example.test');
    }

    public function test_the_vhost_of_a_deleted_domain_naming_its_removed_certificate_is_removed_and_the_reload_goes_out(): void
    {
        $host = $this->host([[self::missingCertificate('gone.example.test'), 1], [self::PASSES, 0]]);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['gone.example.test'], $host->removed);
        $this->assertSame([], $host->renderedAgain);
        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    public function test_every_stray_vhost_nginx_stops_at_is_removed_in_turn(): void
    {
        $host = $this->host([
            [self::missingCertificate('gone-1.example.test'), 1],
            [self::brokenVhost('gone-2.example.test'), 1],
            [self::PASSES, 0],
        ]);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['gone-1.example.test', 'gone-2.example.test'], $host->removed);
        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    public function test_a_stray_vhost_nginx_still_stops_at_once_removed_is_refused_without_a_loop(): void
    {
        $host = $this->host([[self::brokenVhost('gone.example.test'), 1], [self::brokenVhost('gone.example.test'), 1]]);

        try {
            $this->proxy($host)->reloadRouting();
            $this->fail('the reload must be refused');
        } catch (WebserverConfigRejectedException) {
        }

        $this->assertSame(['gone.example.test'], $host->removed);
        $this->assertSame([], $host->execs, 'no reload may be sent');
    }

    public function test_a_stored_domain_is_rendered_again_and_a_stray_one_removed_in_one_test_run(): void
    {
        $host = $this->host([
            [self::missingCertificate('other.example.test'), 1],
            [self::missingCertificate('gone.example.test'), 1],
            [self::PASSES, 0],
        ]);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['other.example.test'], $host->renderedAgain);
        $this->assertSame(['gone.example.test'], $host->removed);
        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    public function test_the_engines_own_files_are_never_removed(): void
    {
        $host = $this->host([[self::brokenVhost('app-lite', 'app-lite.conf'), 1], [self::PASSES, 0]]);

        $this->expectException(WebserverConfigRejectedException::class);
        try {
            $this->proxy($host)->reloadRouting();
        } finally {
            $this->assertSame([], $host->removed);
            $this->assertSame([], $host->execs);
        }
    }

    private static function missingCertificate(string $domain): string
    {
        return "nginx: [emerg] cannot load certificate \"/opt/panelalpha/shared-hosting/users/gone/ssl-certs/{$domain}.pem\": "
            .'BIO_new_file() failed (SSL: error:80000002:system library::No such file or directory)'
            ."\nnginx: configuration file /etc/nginx/nginx.conf test failed";
    }

    private static function brokenVhost(string $domain, ?string $file = null): string
    {
        $file ??= "{$domain}.conf";

        return "nginx: [emerg] \"set\" directive is not allowed here in /etc/nginx/conf.d/{$file}:91"
            ."\nnginx: configuration file /etc/nginx/nginx.conf test failed";
    }

    private function proxy(EngineSystem $host): NginxProxy
    {
        return new class($host) extends NginxProxy
        {
            protected function pauseBeforeRecheck(): void {}

            public function listenersMatchConfig(): bool
            {
                return true;
            }
        };
    }

    /**
     * A host whose config tests answer $answers in turn ([output, exit code]); every broker action is recorded,
     * nothing is run, and a vhost rendered again or removed is only noted.
     *
     * @param  list<array{0: string, 1: int}>  $answers
     */
    private function host(array $answers): EngineSystem
    {
        return new class($answers) extends System
        {
            /** @var list<string> */
            public array $execs = [];

            /** @var list<string> */
            public array $renderedAgain = [];

            /** @var list<string> */
            public array $removed = [];

            /** @param  list<array{0: string, 1: int}>  $answers */
            public function __construct(private array $answers) {}

            public function composeFilePath(): string
            {
                return '/opt/panelalpha/shared-hosting/docker-compose.yml';
            }

            public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                [$output, $exit] = array_shift($this->answers) ?? [PHP_EOL, 0];
                $process = Process::fromShellCommandline('printf %s "$OUT" >&2; exit '.$exit, null, ['OUT' => $output]);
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
                return new class($this) extends Webserver
                {
                    public function __construct(private readonly EngineSystem $host)
                    {
                        parent::__construct($host);
                    }

                    protected function renderDomainConfigAgain(Domain $domain): void
                    {
                        $this->host->renderedAgain[] = $domain->domain;
                    }

                    protected function deleteStrayVhost(string $name): void
                    {
                        $this->host->removed[] = $name;
                    }
                };
            }
        };
    }
}
