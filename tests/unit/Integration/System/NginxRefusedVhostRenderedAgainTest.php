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
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * One project's vhost decides `nginx -t` for the whole host, so the vhost nginx names is rendered once more from what
 * is stored and the test repeated; only a vhost that still fails refuses.
 */
class NginxRefusedVhostRenderedAgainTest extends TestCase
{
    use InMemoryDatabase;

    private const MISSING_CERT = 'nginx: [emerg] cannot load certificate "/opt/panelalpha/shared-hosting/users/other/ssl-certs/other.example.test.pem": '
        .'BIO_new_file() failed (SSL: error:80000002:system library::No such file or directory)'
        ."\nnginx: configuration file /etc/nginx/nginx.conf test failed";

    private const BROKEN_VHOST = 'nginx: [emerg] "set" directive is not allowed here in /etc/nginx/conf.d/other.example.test.conf:91'
        ."\nnginx: configuration file /etc/nginx/nginx.conf test failed";

    private const PASSES = 'nginx: configuration file /etc/nginx/nginx.conf test is successful';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->makeMainDomain($this->makeUser('other', [], 'other.example.test'), 'other.example.test');
    }

    public function test_a_vhost_naming_a_missing_certificate_is_rendered_again_and_the_reload_goes_out(): void
    {
        $host = $this->host([[self::MISSING_CERT, 1], [self::PASSES, 0]]);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['other.example.test'], $host->renderedAgain);
        $this->assertSame(['compose.nginxConfigTest', 'compose.nginxConfigTest'], $host->onHost);
        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    public function test_a_broken_vhost_of_another_project_is_rendered_again_and_the_reload_goes_out(): void
    {
        $host = $this->host([[self::BROKEN_VHOST, 1], [self::PASSES, 0]]);

        $this->proxy($host)->reloadRouting();

        $this->assertSame(['other.example.test'], $host->renderedAgain);
        $this->assertSame(['compose.nginxReload'], $host->execs);
    }

    public function test_a_vhost_that_still_fails_once_rendered_again_is_refused(): void
    {
        $host = $this->host([[self::BROKEN_VHOST, 1], [self::BROKEN_VHOST, 1]]);

        try {
            $this->proxy($host)->reloadRouting();
            $this->fail('the reload must be refused');
        } catch (WebserverConfigRejectedException) {
        }

        $this->assertSame(['other.example.test'], $host->renderedAgain, 'rendered again once, not in a loop');
        $this->assertSame([], $host->execs, 'no reload may be sent');
    }

    public function test_a_verdict_naming_a_file_that_is_no_domain_is_refused_without_rendering_anything(): void
    {
        $verdict = str_replace('other.example.test.conf', 'zz-not-a-domain.conf', self::BROKEN_VHOST);
        $host = $this->host([[$verdict, 1], [self::PASSES, 0]]);

        $this->expectException(WebserverConfigRejectedException::class);
        try {
            $this->proxy($host)->reloadRouting();
        } finally {
            $this->assertSame([], $host->renderedAgain);
            $this->assertSame([], $host->execs);
        }
    }

    public function test_the_domain_is_read_from_either_verdict(): void
    {
        $this->assertSame('other.example.test', Webserver::domainNamedByNginxVerdict(self::MISSING_CERT));
        $this->assertSame('other.example.test', Webserver::domainNamedByNginxVerdict(self::BROKEN_VHOST));
        $this->assertSame('shop.example.test', Webserver::domainNamedByNginxVerdict(
            'nginx: [emerg] cannot load certificate key "/opt/panelalpha/shared-hosting/users/shop/ssl-certs/Shop.Example.Test.key": no such file'
        ));
        $this->assertNull(Webserver::domainNamedByNginxVerdict('nginx: [emerg] unknown directive "foo" in /etc/nginx/nginx.conf:12'));
        $this->assertNull(Webserver::domainNamedByNginxVerdict('nginx: [emerg] bind() to '.TestNetwork::ANY.':80 failed (98: Address in use)'));
        $this->assertNull(Webserver::domainNamedByNginxVerdict('in /etc/nginx/conf.d/other.example.test.conf:3'), 'only nginx\'s own verdict counts');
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
     * nothing is run, and a domain rendered again is only noted.
     *
     * @param  list<array{0: string, 1: int}>  $answers
     */
    private function host(array $answers): EngineSystem
    {
        return new class($answers) extends System
        {
            /** @var list<string> */
            public array $onHost = [];

            /** @var list<string> */
            public array $execs = [];

            /** @var list<string> */
            public array $renderedAgain = [];

            /** @param  list<array{0: string, 1: int}>  $answers */
            public function __construct(private array $answers) {}

            public function composeFilePath(): string
            {
                return '/opt/panelalpha/shared-hosting/docker-compose.yml';
            }

            public function runProcessOnHost(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->onHost[] = (string) LocalRoot::action(is_array($cmd) ? array_values($cmd) : []);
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
                };
            }
        };
    }
}
