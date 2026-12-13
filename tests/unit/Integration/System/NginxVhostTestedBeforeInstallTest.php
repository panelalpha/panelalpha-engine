<?php

namespace Tests\Integration\System;

use App\Exceptions\WebserverConfigRejectedException;
use App\Lib\Domains\NewDomain;
use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxConfigInstall;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\ProxyRulePorts;
use Tests\Integration\System\Webserver\WebserverHostDouble;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A vhost nginx refuses is never left in `conf.d`: nginx refuses its whole configuration over one such file, so the
 * domain is not served and every later reload on the host is refused. The file is renamed into place, `nginx -t` runs
 * with it there, and a refused render is replaced by the file it replaced (or by none).
 *
 * `nginx -t` here is a structural check of every file in the vhosts directory, in nginx's include order: a directive
 * or a `}` at http level is refused, naming the file and line as nginx does.
 */
class NginxVhostTestedBeforeInstallTest extends TestCase
{
    use InMemoryDatabase;

    private const VHOSTS = '/opt/engine/webserver-config/nginx-proxy/vhosts';

    /** A container addon created with no_ssl and a failed restore-into both rendered this shape: the TLS server's body alone. */
    private const HEADLESS_TLS_BODY = <<<'BLADE'
        server {
            listen 80;
            server_name {{ $domain }};
        }
            set $proxyupstream {{ $user }};
            location / {
                proxy_pass http://$proxyupstream;
            }
        }

        BLADE;

    private WebserverHostDouble $host;

    private string $templates;

    /** @var list<string> each `nginx -t` verdict, in order */
    private array $tests = [];

    /** @var list<string> */
    private array $renderedAgain = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
        $this->templates = sys_get_temp_dir().'/vhost-guard-'.bin2hex(random_bytes(4));
        mkdir($this->templates.'/dind', 0777, true);
        $this->useTemplate((string) file_get_contents($this->repo('templates/dind/virtualHost-nginx-proxy.blade.php')));
        $this->host = new WebserverHostDouble($this->templates);
        $this->host->webserver = $this->webserver();
        $this->host->files['/opt/engine/templates/webserver-nginx-proxy.blade.php'] = (string) file_get_contents($this->repo('templates/webserver-nginx-proxy.blade.php'));
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, 'nginx-proxy');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        Setting::clearRuntimeSettings();
        @unlink($this->templates.'/dind/virtualHost-nginx-proxy.blade.php');
        @rmdir($this->templates.'/dind');
        @rmdir($this->templates);
        parent::tearDown();
    }

    public function test_a_container_addon_domain_created_without_ssl_renders_a_vhost_nginx_accepts(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'app_port' => 3000], 'shop.example.test');
        $this->makeMainDomain($user, 'shop.example.test');
        // What the panel's `POST /api/server-accounts/{id}/domains {"type":"addon","no_ssl":true}` stores.
        $addon = Domain::query()->create([
            'user_id' => $user->id,
            'domain' => 'addon.example.test',
            'type' => 'addon',
            'details' => NewDomain::details('addon.example.test', true, []),
        ]);
        $this->rule(80, 'shop', 'addon.example.test');
        $this->rule(443, 'shop', 'addon.example.test');
        // A certificate on disk changes nothing: SSL is off for this domain.
        $certs = $this->host->projectDirPath('shop').'/ssl-certs';
        $this->host->files["{$certs}/addon.example.test.pem"] = 'pem';
        $this->host->files["{$certs}/addon.example.test.key"] = 'key';

        $this->proxy()->addDomain($addon);

        $vhost = $this->host->files[self::VHOSTS.'/addon.example.test.conf'];
        $this->assertSame('', self::outsideServerBlocks($vhost), 'nothing may sit at http level');
        $this->assertStringNotContainsString('ssl_certificate', $vhost);
        $this->assertNull(self::nginxTest($this->host->files), 'nginx accepts the configuration');
        $this->assertSame(['ok'], $this->tests);
    }

    public function test_a_broken_render_is_refused_and_the_previous_vhost_stays_byte_for_byte(): void
    {
        $domain = $this->dindDomain('shop', 'shop.example.test');
        $previous = "server {\n    listen 80;\n    server_name shop.example.test;\n}\n# kept as it was\n";
        $this->host->files[self::VHOSTS.'/shop.example.test.conf'] = $previous;
        $this->useTemplate(self::HEADLESS_TLS_BODY);

        try {
            $this->proxy()->rebuildDomainConfig($domain);
            $this->fail('nginx refuses this render, so the change must be refused');
        } catch (WebserverConfigRejectedException $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertStringContainsString(
                'nginx said: nginx: [emerg] "set" directive is not allowed here in /etc/nginx/conf.d/shop.example.test.conf:5',
                $e->getMessage()
            );
        }

        $this->assertSame($previous, $this->host->files[self::VHOSTS.'/shop.example.test.conf']);
        $this->assertNull(self::nginxTest($this->host->files));
        $this->assertSame([], $this->reloads(), 'no reload may be sent');
    }

    public function test_a_broken_first_render_leaves_no_file(): void
    {
        $domain = $this->dindDomain('shop', 'shop.example.test');
        $this->useTemplate(self::HEADLESS_TLS_BODY);

        $this->expectException(WebserverConfigRejectedException::class);
        try {
            $this->proxy()->addDomain($domain);
        } finally {
            $this->assertArrayNotHasKey(self::VHOSTS.'/shop.example.test.conf', $this->host->files);
            $this->assertSame([], $this->vhostsDirFiles(), 'no staged or refused file is left either');
        }
    }

    public function test_a_good_render_replaces_the_vhost_and_the_reload_goes_out(): void
    {
        $domain = $this->dindDomain('shop', 'shop.example.test');
        $this->host->files[self::VHOSTS.'/shop.example.test.conf'] = "server {\n    listen 80;\n}\n";
        $proxy = $this->proxy();

        $proxy->rebuildDomainConfig($domain);
        $proxy->reloadRouting();

        $vhost = $this->host->files[self::VHOSTS.'/shop.example.test.conf'];
        $this->assertStringContainsString('server_name  shop.example.test', $vhost);
        $this->assertStringContainsString('replace '.self::VHOSTS.'/shop.example.test.conf ', $this->host->snapshot());
        $this->assertSame(['ok'], $this->tests, 'the render is tested once');
        $this->assertCount(1, $this->reloads());
    }

    public function test_a_failed_restore_into_leaves_no_vhost_nginx_refuses(): void
    {
        // A restore into a new project that failed at useradd: the project's directory was never made, so no
        // certificate can be self-signed for the domain, though its SSL is on.
        $domain = $this->dindDomain('restored', 'restored.example.test');
        $this->assertDirectoryDoesNotExist($this->host->projectDirPath('restored'));

        // The container template before the TLS server was put back inside its condition: its body alone, at http
        // level.
        $this->useTemplate(self::withoutTheTlsCondition((string) file_get_contents($this->repo('templates/dind/virtualHost-nginx-proxy.blade.php'))));
        try {
            $this->proxy()->addDomain($domain);
            $this->fail('nginx refuses this render');
        } catch (WebserverConfigRejectedException) {
        }
        $this->assertSame([], $this->vhostsDirFiles(), 'the refused render is not left behind');

        // The current template renders the plain server only, which nginx accepts.
        $this->useTemplate((string) file_get_contents($this->repo('templates/dind/virtualHost-nginx-proxy.blade.php')));
        $this->proxy()->addDomain($domain);
        $this->assertSame('', self::outsideServerBlocks($this->host->files[self::VHOSTS.'/restored.example.test.conf']));
        $this->assertNull(self::nginxTest($this->host->files));
    }

    public function test_another_projects_broken_vhost_is_rendered_again_once_and_the_new_vhost_stays(): void
    {
        $this->dindDomain('other', 'other.example.test');
        $this->host->files[self::VHOSTS.'/other.example.test.conf'] = "    set \$x 1;\n}\n";
        $domain = $this->dindDomain('shop', 'shop.example.test');

        $this->proxy()->addDomain($domain);

        $this->assertSame(['other.example.test'], $this->renderedAgain);
        $this->assertSame(['other.example.test.conf:1', 'ok'], $this->tests, 'one test, one render again, one test');
        $this->assertArrayHasKey(self::VHOSTS.'/shop.example.test.conf', $this->host->files);
    }

    public function test_a_render_that_nginx_refuses_at_a_file_it_cannot_fix_is_put_back(): void
    {
        $this->host->files[self::VHOSTS.'/zz-not-a-domain.conf'] = "}\n";
        $domain = $this->dindDomain('shop', 'shop.example.test');

        $this->expectException(WebserverConfigRejectedException::class);
        $this->expectExceptionMessage('What nginx said is in the engine log.');
        try {
            $this->proxy()->addDomain($domain);
        } finally {
            $this->assertArrayNotHasKey(self::VHOSTS.'/shop.example.test.conf', $this->host->files);
            $this->assertSame([], $this->renderedAgain);
        }
    }

    public function test_a_whole_host_render_tests_once_and_puts_back_only_the_file_nginx_refuses(): void
    {
        $good = $this->dindDomain('good', 'good.example.test');
        $bad = $this->dindDomain('bad', 'bad.example.test');
        $previous = "server {\n    listen 80;\n    server_name bad.example.test;\n}\n";
        $this->host->files[self::VHOSTS.'/bad.example.test.conf'] = $previous;
        $proxy = $this->proxy();
        $template = (string) file_get_contents($this->repo('templates/dind/virtualHost-nginx-proxy.blade.php'));
        // Only bad.example.test renders the broken shape.
        $this->useTemplate("@if (\$domain === 'bad.example.test')\n".self::HEADLESS_TLS_BODY."@else\n{$template}@endif\n");

        $proxy->rebuildConfig([$good, $bad]);

        $this->assertSame($previous, $this->host->files[self::VHOSTS.'/bad.example.test.conf']);
        $this->assertStringContainsString('server_name  good.example.test', $this->host->files[self::VHOSTS.'/good.example.test.conf']);
        $this->assertSame(['bad.example.test.conf:5', 'ok'], $this->tests, 'one test for the batch, one after the put-back');
    }

    public function test_an_unchanged_vhost_is_neither_written_nor_tested(): void
    {
        $domain = $this->dindDomain('shop', 'shop.example.test');
        $proxy = $this->proxy();
        $proxy->addDomain($domain);
        $this->tests = [];
        $this->host->journal = [];

        $proxy->rebuildDomainConfig($domain);

        $this->assertSame([], $this->tests);
        $this->assertStringNotContainsString('replace '.self::VHOSTS, $this->host->snapshot());
    }

    public function test_the_refused_file_is_read_from_nginx_verdict(): void
    {
        $paths = [self::VHOSTS.'/shop.example.test.conf', self::VHOSTS.'/proxy-rule-80-shop.conf'];

        $this->assertSame($paths[0], NginxConfigInstall::fileNamedIn(
            "nginx: [emerg] \"set\" directive is not allowed here in /etc/nginx/conf.d/shop.example.test.conf:110\nnginx: configuration file /etc/nginx/nginx.conf test failed",
            $paths
        ));
        $this->assertSame($paths[0], NginxConfigInstall::fileNamedIn(
            'nginx: [emerg] cannot load certificate "/opt/panelalpha/shared-hosting/users/shop/ssl-certs/shop.example.test.pem": BIO_new_file() failed',
            $paths
        ));
        $this->assertSame($paths[1], NginxConfigInstall::fileNamedIn('nginx: [emerg] unexpected "}" in /etc/nginx/conf.d/proxy-rule-80-shop.conf:3', $paths));
        $this->assertNull(NginxConfigInstall::fileNamedIn('nginx: [emerg] unexpected "}" in /etc/nginx/conf.d/other.example.test.conf:3', $paths));
        $this->assertNull(NginxConfigInstall::fileNamedIn('nginx: [emerg] unknown directive "foo" in /etc/nginx/nginx.conf:12', $paths));
    }

    private function dindDomain(string $username, string $name): Domain
    {
        return $this->makeMainDomain($this->makeUser($username, ['template' => 'dind', 'app_port' => 3000], $name), $name);
    }

    private function rule(int $port, string $username, string $serverName): void
    {
        ProxyRule::query()->create([
            'owner_scope' => 'user', 'username' => $username, 'enabled' => true, 'transport' => 'http',
            'listen_ip' => '*', 'listen_port' => $port, 'server_name' => $serverName,
            'upstream_host' => $username, 'upstream_port' => 3000, 'upstream_protocol' => 'http', 'is_generated' => true,
        ]);
    }

    private function useTemplate(string $template): void
    {
        file_put_contents($this->templates.'/dind/virtualHost-nginx-proxy.blade.php', $template);
    }

    /** @return list<string> every file in the vhosts directory */
    private function vhostsDirFiles(): array
    {
        return array_values(array_filter(array_keys($this->host->files), static fn (string $path): bool => dirname($path) === self::VHOSTS));
    }

    /** @return list<string> */
    private function reloads(): array
    {
        return array_values(array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'nginxReload')));
    }

    private function proxy(): NginxProxy
    {
        return new class($this->host) extends NginxProxy
        {
            protected function proxyRulePorts(): ProxyRulePorts
            {
                return new class extends ProxyRulePorts
                {
                    public function sync(array $rules): bool
                    {
                        return true;
                    }
                };
            }

            protected function pauseBeforeRecheck(): void {}

            public function listenersMatchConfig(): bool
            {
                return true;
            }
        };
    }

    /** The engine's webserver facade, with `nginx -t` answered by {@see nginxTest()} over the host's files. */
    private function webserver(): Webserver
    {
        $test = $this;

        return new class($this->host, $test) extends Webserver
        {
            public function __construct(private readonly WebserverHostDouble $files, private readonly NginxVhostTestedBeforeInstallTest $test)
            {
                parent::__construct($files);
            }

            public function nginxConfigRefusal(string $service = 'sites-http'): ?string
            {
                return $this->test->recordTest(NginxVhostTestedBeforeInstallTest::nginxTest($this->files->files));
            }

            protected function renderDomainConfigAgain(Domain $domain): void
            {
                $this->test->recordRenderedAgain($domain->domain);
                // Rendered again from what is stored: a plain server.
                $this->files->files[self::vhost($domain->domain)] = "server {\n    listen 80;\n    server_name {$domain->domain};\n}\n";
            }

            private static function vhost(string $domain): string
            {
                return '/opt/engine/webserver-config/nginx-proxy/vhosts/'.$domain.'.conf';
            }
        };
    }

    /** @internal for the webserver double */
    public function recordTest(?string $output): ?string
    {
        $this->tests[] = $output === null ? 'ok' : (preg_match('~conf\.d/(\S+:\d+)~', $output, $m) === 1 ? $m[1] : $output);

        return $output;
    }

    /** @internal for the webserver double */
    public function recordRenderedAgain(string $domain): void
    {
        $this->renderedAgain[] = $domain;
    }

    /**
     * `nginx -t` over the vhosts directory, in its include order (`conf.d/*.conf`, sorted): nginx's output for the
     * first file with a directive or a `}` at http level, null when every file passes.
     *
     * @param  array<string, string>  $files
     */
    public static function nginxTest(array $files): ?string
    {
        ksort($files);
        foreach ($files as $path => $contents) {
            if (dirname($path) !== self::VHOSTS || ! str_ends_with($path, '.conf')) {
                continue;
            }
            $problem = self::httpLevelProblem($contents);
            if ($problem !== null) {
                [$what, $line] = $problem;

                return "nginx: [emerg] {$what} in /etc/nginx/conf.d/".basename($path).":{$line}\n"
                    .'nginx: configuration file /etc/nginx/nginx.conf test failed';
            }
        }

        return null;
    }

    /** @return ?array{0: string, 1: int} what nginx says and the line, for the first statement at http level */
    private static function httpLevelProblem(string $contents): ?array
    {
        $depth = 0;
        foreach (preg_split('/\R/', $contents) ?: [] as $index => $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));
            if ($line === '') {
                continue;
            }
            if ($depth === 0 && ! str_ends_with($line, '{') && ! str_starts_with($line, '}')) {
                return ['"'.strtok($line, " \t;").'" directive is not allowed here', $index + 1];
            }
            $depth += substr_count($line, '{') - substr_count($line, '}');
            if ($depth < 0) {
                return ['unexpected "}"', $index + 1];
            }
        }

        return null;
    }

    /** What is left of a vhost once every top-level `server { … }` and every comment is taken out. */
    private static function outsideServerBlocks(string $vhost): string
    {
        $vhost = (string) preg_replace('/#[^\n]*/', '', $vhost);
        $outside = '';
        $depth = 0;
        $length = strlen($vhost);
        for ($i = 0; $i < $length; $i++) {
            if ($depth === 0 && preg_match('/\Gserver\s*\{/', $vhost, $m, 0, $i) === 1) {
                $i += strlen($m[0]) - 1;
                $depth = 1;

                continue;
            }
            if ($depth > 0) {
                $depth += match ($vhost[$i]) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };

                continue;
            }
            $outside .= $vhost[$i];
        }

        return trim($outside);
    }

    /**
     * The container template as it was before its TLS server was put back inside `@if (edge_internal ||
     * ssl_enabled)`: that server's opener depended on a certificate, its body did not.
     */
    private static function withoutTheTlsCondition(string $template): string
    {
        $comment = '~\{\{-- The second server exists only behind an edge.*?--\}\}\n@if \(!empty\(\$edge_internal\) \|\| !empty\(\$ssl_enabled\)\)\n~s';
        $old = (string) preg_replace($comment, '', $template, 1, $opened);
        $old = (string) preg_replace('~^@else\n    server \{~m', "@elseif (!empty(\$ssl_enabled))\n    server {", $old, 1, $branch);
        $old = (string) preg_replace('~^@endif\n(@foreach \(\$proxy_extra)~m', '$1', $old, 1, $closed);
        if ($opened + $branch + $closed !== 3) {
            throw new \LogicException('The container template changed; update how this test takes its TLS condition out.');
        }

        return $old;
    }

    private function repo(string $path): string
    {
        return dirname(base_path()).'/'.$path;
    }
}
