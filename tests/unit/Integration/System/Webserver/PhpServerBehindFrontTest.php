<?php

namespace Tests\Integration\System\Webserver;

use App\Jobs\RemoveOpenlitespeedConfigBackups;
use App\Models\Domain;
use App\Models\Setting;
use App\System;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Apache;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\WebserverInterface;
use Illuminate\Support\Facades\Bus;
use ReflectionProperty;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Each webserver as the shared PHP server behind nginx-proxy renders for loopback only, port 8098, no TLS, no
 * app-lite, no ACME and no ModSecurity, which the front does; the visitor's address and scheme come from the front.
 */
class PhpServerBehindFrontTest extends TestCase
{
    use InMemoryDatabase;

    private const LS_CONFIG = '/opt/engine/webserver-config/litespeed/httpd_config.xml';

    private const OLS_CONFIG = '/opt/engine/webserver-config/openlitespeed/httpd_config.conf';

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'default_ipv6' => '2001:db8::7',
            'modsec' => json_encode(['mode' => 'on']),
        ]);
        config([
            'env.APP_LITE_PROXY_ENABLED' => true,
            'env.APP_LITE_CA_PORT' => null,
            'env.APP_LITE_AA_PORT' => 8443,
            'env.APP_LITE_CA_DOMAIN' => null,
            'env.APP_LITE_AA_DOMAIN' => null,
            'env.APP_LITE_PROXY_CA_HOST' => 'panel',
            'env.APP_LITE_PROXY_CA_PORT' => 80,
            'env.APP_LITE_PROXY_AA_HOST' => 'panel',
            'env.APP_LITE_PROXY_AA_PORT' => 80,
        ]);
        $templates = dirname(base_path()).'/templates';
        $this->host = new WebserverHostDouble($templates);
        // The main configs are read from the engine's own copy of the templates.
        foreach (['webserver-apache', 'webserver-nginx', 'virtualHost-apache-app-lite', 'virtualHost-nginx-app-lite'] as $name) {
            $this->host->files["/opt/engine/templates/{$name}.blade.php"] = (string) file_get_contents("{$templates}/{$name}.blade.php");
        }
        $this->host->files[self::LS_CONFIG] = "<?xml version=\"1.0\"?>\n<httpServerConfig>\n  <listenerList>\n    <listener><name>old</name></listener>\n  </listenerList>\n  <virtualHostList>\n  </virtualHostList>\n</httpServerConfig>\n";
        $this->host->files[self::OLS_CONFIG] = "serverName engine\n\nlistener Default {\n  address *:80\n  secure 0\n}\n";
    }

    protected function tearDown(): void
    {
        $this->facadeState(null, null);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_apache_listens_on_loopback_without_tls_and_trusts_the_front(): void
    {
        $domain = $this->domainWithCertificate('alice', 'alice.test', 'crt');

        (new Apache($this->host))->placeBehindFront()->rebuildConfig([$domain]);

        $main = $this->host->files['/opt/engine/webserver-config/apache/httpd.conf'];
        $this->assertStringContainsString('Listen '.TestNetwork::LOOPBACK.":8098\n", $main);
        $this->assertStringNotContainsString('Listen 443', $main);
        $this->assertStringNotContainsString(':443', $main);
        $this->assertStringContainsString("RemoteIPHeader X-Forwarded-For\nRemoteIPInternalProxy ".TestNetwork::LOOPBACK."\n", $main);
        $this->assertStringContainsString('SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on', $main);
        // PHP sees the visitor's port, not 8098.
        $this->assertStringContainsString('ProxyFCGISetEnvIf "%{HTTP:X-Forwarded-Port} =~ /^[0-9]+$/" SERVER_PORT "%{HTTP:X-Forwarded-Port}"', $main);
        $this->assertStringNotContainsString('cloudflare-realip', $main);
        $this->assertStringNotContainsString('modsecurity on', $main);

        $vhost = $this->host->files['/opt/engine/webserver-config/apache/vhosts/alice.test.conf'];
        $this->assertStringContainsString('<VirtualHost  '.TestNetwork::LOOPBACK.':8098', $vhost);
        $this->assertStringNotContainsString('SSLEngine', $vhost);
        $this->assertStringNotContainsString(TestNetwork::DOCUMENTATION_2, $vhost);
        $this->assertStringContainsString('SetHandler "proxy:fcgi://alice:9082"', $vhost);
        $this->assertArrayNotHasKey('/opt/engine/webserver-config/apache/vhosts/app-lite.conf', $this->host->files);
    }

    public function test_apache_as_the_front_is_unchanged(): void
    {
        $this->domainWithCertificate('alice', 'alice.test', 'crt');

        (new Apache($this->host))->rebuildConfig();

        $main = $this->host->files['/opt/engine/webserver-config/apache/httpd.conf'];
        $this->assertStringContainsString("Listen 80\nListen 443\n", $main);
        $this->assertStringContainsString('modsecurity on', $main);
        $this->assertStringNotContainsString('X-Forwarded-Port', $main, 'a front trusts no client header');
        $this->assertStringContainsString('SSLEngine on', $this->host->files['/opt/engine/webserver-config/apache/vhosts/alice.test.conf']);
    }

    public function test_apache_behind_the_front_reloads_in_sites_backend(): void
    {
        (new Apache($this->host))->placeBehindFront()->reload();
        (new Apache($this->host))->reload();

        $this->assertSame([
            'exec ["/usr/local/lib/panelalpha/pa-root","compose.phpServerApacheGraceful","--","/opt/engine/docker-compose.yml"]',
            'exec ["/usr/local/lib/panelalpha/pa-root","compose.apacheGraceful","--","/opt/engine/docker-compose.yml"]',
        ], $this->host->journal);
    }

    public function test_nginx_listens_on_loopback_and_passes_the_visitors_scheme_to_php(): void
    {
        $domain = $this->domainWithCertificate('alice', 'alice.test', 'pem');

        (new Nginx($this->host))->placeBehindFront()->rebuildConfig([$domain]);

        $main = $this->host->files['/opt/engine/webserver-config/nginx/nginx.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8098 default_server;', $main);
        $this->assertStringNotContainsString('443', $main);
        $this->assertStringContainsString('set_real_ip_from '.TestNetwork::LOOPBACK.";\n    real_ip_header X-Forwarded-For;", $main);
        $this->assertStringContainsString('map $http_x_forwarded_proto $pa_forwarded_https', $main);
        $this->assertStringNotContainsString('modsecurity on', $main);
        $this->assertStringNotContainsString('fallbackproxyhost', $main);

        $vhost = $this->host->files['/opt/engine/webserver-config/nginx/vhosts/alice.test.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8098;', $vhost);
        $this->assertStringNotContainsString('ssl', $vhost);
        $this->assertStringContainsString('fastcgi_param  HTTPS $pa_forwarded_https if_not_empty;', $vhost);
        $this->assertStringContainsString("map \$http_x_forwarded_port \$pa_forwarded_port {\n        \"~^[0-9]+\$\" \$http_x_forwarded_port;\n        default \$server_port;", $main);
        $this->assertStringContainsString('fastcgi_param  SERVER_PORT $pa_forwarded_port;', $vhost);
        $this->assertStringContainsString('fastcgi_pass $userhost:9082;', $vhost);
        $this->assertArrayNotHasKey('/opt/engine/webserver-config/nginx/vhosts/app-lite.conf', $this->host->files);
    }

    public function test_nginx_behind_the_front_only_reloads_in_sites_backend(): void
    {
        $nginx = (new Nginx($this->host))->placeBehindFront();
        $nginx->reload(true);
        $nginx->restart();

        $this->assertSame(array_fill(0, 2, 'exec ["/usr/local/lib/panelalpha/pa-root","compose.phpServerNginxReload","--","/opt/engine/docker-compose.yml"]'), $this->host->journal);
    }

    public function test_openlitespeed_has_one_loopback_listener_and_trusts_the_front(): void
    {
        $this->domainWithCertificate('alice', 'alice.test', 'pem');

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();

        $config = $this->host->files[self::OLS_CONFIG];
        $loopback = TestNetwork::LOOPBACK;
        $this->assertStringContainsString("listener {$loopback} {\n  address                 {$loopback}:8098\n  secure                  0\n", $config);
        $this->assertStringNotContainsString('-SSL', $config);
        $this->assertStringNotContainsString('webadmin', $config);
        $this->assertStringNotContainsString('app-lite', $config);
        $this->assertStringNotContainsString(TestNetwork::DOCUMENTATION_2, $config);
        $this->assertStringContainsString("useIpInProxyHeader 2\naccessControl {\n  allow ALL, {$loopback}T\n}", $config);
        $vhost = $this->host->files['/opt/engine/webserver-config/openlitespeed/vhosts/alice.test.conf'];
        $this->assertStringNotContainsString('vhssl', $vhost);
        $this->assertStringContainsString("RewriteCond %{HTTP:X-Forwarded-Port} ^[0-9]+\$\n  RewriteRule .* - [E=SERVER_PORT:%{HTTP:X-Forwarded-Port}]", $vhost, 'PHP sees the visitor\'s port, not 8098');
    }

    public function test_litespeed_has_one_loopback_listener_and_reloads_in_sites_backend(): void
    {
        $this->domainWithCertificate('alice', 'alice.test', 'pem');

        $litespeed = (new Litespeed($this->host))->placeBehindFront();
        $litespeed->rebuildConfig();
        $litespeed->reload();

        $config = $this->host->files[self::LS_CONFIG];
        $loopback = TestNetwork::LOOPBACK;
        $this->assertStringContainsString("<address>{$loopback}:8098</address>", $config);
        $this->assertStringNotContainsString(':443', $config);
        $this->assertStringContainsString("<httpServerConfig>\n  <!-- panelalpha-cloudflare-realip-begin -->\n<useIpInProxyHeader>2</useIpInProxyHeader>", $config);
        $this->assertMatchesRegularExpression("#<security>.*<accessControl>\\s*<allow>ALL, {$loopback}T</allow>#s", $config);
        $this->assertStringContainsString("RewriteCond %{HTTP:X-Forwarded-Port} ^[0-9]+\$\nRewriteRule .* - [E=SERVER_PORT:%{HTTP:X-Forwarded-Port}]", $this->host->files['/opt/engine/webserver-config/litespeed/vhosts/alice.test.xml']);
        $this->assertContains(
            'run ["/usr/local/lib/panelalpha/pa-root","compose.phpServerLitespeedControl","--","/opt/engine/docker-compose.yml","restart"]',
            $this->host->journal,
        );
    }

    /**
     * A fresh engine with only the panel (a Docker project) has no PHP site: the switch from an (Open)LiteSpeed edge
     * back to nginx-proxy waits for the loopback port 8098, so the listener is there with the fallback alone, or the
     * switch rolls back after 60 s.
     */
    public function test_openlitespeed_behind_the_front_listens_on_loopback_with_no_php_site(): void
    {
        $this->domainWithCertificate('panel', 'panel.test', 'pem', ['template' => 'dind']);

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();

        $config = $this->host->files[self::OLS_CONFIG];
        $loopback = TestNetwork::LOOPBACK;
        $this->assertStringContainsString("listener {$loopback} {\n  address                 {$loopback}:8098\n  secure                  0\n  map fallback *\n}", $config);
        $this->assertStringNotContainsString('panel.test', $config);
        $this->assertStringContainsString('virtualhost fallback {', $config);
    }

    public function test_litespeed_behind_the_front_listens_on_loopback_with_no_site_at_all(): void
    {
        (new Litespeed($this->host))->placeBehindFront()->rebuildConfig();

        $config = $this->host->files[self::LS_CONFIG];
        $loopback = TestNetwork::LOOPBACK;
        $this->assertMatchesRegularExpression("#<listener>\\s*<name>{$loopback}</name>\\s*<address>{$loopback}:8098</address>#", $config);
        $this->assertStringNotContainsString('<name>old</name>', $config);
        $this->assertStringNotContainsString(':443', $config);
    }

    public function test_openlitespeed_as_the_front_with_no_user_still_writes_no_loopback_listener(): void
    {
        (new Openlitespeed($this->host))->rebuildConfig();

        $this->assertStringNotContainsString(':8098', $this->host->files[self::OLS_CONFIG]);
    }

    public function test_a_docker_or_git_project_gets_no_vhost_behind_the_front_and_an_old_one_is_pruned(): void
    {
        $engine = sys_get_temp_dir().'/behind-front-'.bin2hex(random_bytes(4));
        $vhosts = "{$engine}/webserver-config/apache/vhosts";
        mkdir($vhosts, 0777, true);
        // Left from a render before Docker projects were kept out: pruning reads the directory itself.
        file_put_contents("{$vhosts}/bob.test.conf", 'old');
        $templates = dirname(base_path()).'/templates';
        $this->host = new WebserverHostDouble($templates, $engine);
        foreach (['webserver-apache', 'virtualHost-apache-app-lite'] as $name) {
            $this->host->files["{$engine}/templates/{$name}.blade.php"] = (string) file_get_contents("{$templates}/{$name}.blade.php");
        }
        try {
            $php = $this->domainWithCertificate('alice', 'alice.test', 'crt');
            $docker = $this->domainWithCertificate('bob', 'bob.test', 'crt', ['template' => 'dind']);
            $git = $this->domainWithCertificate('carol', 'carol.test', 'crt', ['git_repo' => 'https://example.test/carol.git']);

            (new Apache($this->host))->placeBehindFront()->rebuildConfig([$php, $docker, $git]);

            $this->assertArrayHasKey("{$vhosts}/alice.test.conf", $this->host->files);
            $this->assertArrayNotHasKey("{$vhosts}/bob.test.conf", $this->host->files);
            $this->assertArrayNotHasKey("{$vhosts}/carol.test.conf", $this->host->files);
            $removed = array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'bob.test.conf'));
            $this->assertNotSame([], $removed, 'the stale Docker vhost is removed');
            $this->assertSame([], array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'alice.test.conf') && str_contains($line, 'remove')));
        } finally {
            exec('rm -rf '.escapeshellarg($engine));
        }
    }

    public function test_an_openlitespeed_render_removes_the_backups_its_admin_leaves_and_keeps_the_config(): void
    {
        $ols = '/opt/engine/webserver-config/openlitespeed';
        $admin = '/opt/engine/webserver-config/openlitespeed-admin';
        // The files exist only on the host double, read through the broker's listing: www-data cannot list these
        // directories on a real host (0750 lsadm), so a driver that globs them itself sees none of this.
        $backups = ["{$ols}/httpd_config.conf0", "{$ols}/httpd_config.conf.txt", "{$ols}/mime.properties0", "{$ols}/templates/ccl.conf0", "{$ols}/templates/rails.conf.txt", "{$admin}/conf/admin_config.conf0"];
        foreach ([...$backups, "{$ols}/templates/ccl.conf", "{$admin}/conf/admin_config.conf", "{$ols}/a/b/c/deep.conf0"] as $file) {
            $this->host->files[$file] = 'x';
        }

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();

        $removals = array_values(array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'removeIfExists')));
        $this->assertCount(1, $removals, 'one broker call removes them all');
        foreach ($backups as $backup) {
            $this->assertStringContainsString($backup, $removals[0]);
            $this->assertArrayNotHasKey($backup, $this->host->files);
        }
        foreach (['httpd_config.conf"', 'ccl.conf"', 'admin_config.conf"', 'deep.conf0'] as $kept) {
            $this->assertStringNotContainsString($kept, $removals[0]);
        }
        $this->assertArrayHasKey(self::OLS_CONFIG, $this->host->files);
    }

    public function test_an_openlitespeed_render_with_no_backups_calls_nothing_extra(): void
    {
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();

        $this->assertSame([], array_values(array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'removeIfExists'))));
    }

    /**
     * Behind nginx-proxy the front redirects (Force HTTPS, the redirect URL) before a request reaches the PHP server,
     * which only ever sees plain HTTP: a Force HTTPS of its own would send the visitor round in a loop.
     */
    public function test_the_php_server_behind_the_front_leaves_the_redirects_to_the_front(): void
    {
        $forced = $this->domainWithCertificate('alice', 'alice.test', 'pem');
        $forced->setDetails([...$forced->getDetails(), 'force_https_redirect' => true]);
        $forced->save();
        $moved = $this->domainWithCertificate('bob', 'bob.test', 'pem');
        $moved->setDetails([...$moved->getDetails(), 'redirect_enabled' => true, 'redirect_url' => 'https://example.test/']);
        $moved->save();

        (new Nginx($this->host))->placeBehindFront()->rebuildConfig();
        (new Apache($this->host))->placeBehindFront()->rebuildConfig();
        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();
        (new Litespeed($this->host))->placeBehindFront()->rebuildConfig();

        foreach (['nginx/vhosts/%s.conf', 'apache/vhosts/%s.conf', 'openlitespeed/vhosts/%s.conf', 'litespeed/vhosts/%s.xml'] as $path) {
            foreach (['alice.test', 'bob.test'] as $name) {
                $vhost = $this->host->files['/opt/engine/webserver-config/'.sprintf($path, $name)];
                $this->assertStringNotContainsString('https://%{HTTP_HOST}', $vhost, $path);
                $this->assertStringNotContainsString('return 301 https://$host', $vhost, $path);
                $this->assertStringNotContainsString('example.test', $vhost, $path);
            }
        }
    }

    public function test_apache_as_the_front_redirects_a_php_site_that_forces_https(): void
    {
        $forced = $this->domainWithCertificate('alice', 'alice.test', 'crt');
        $forced->setDetails([...$forced->getDetails(), 'force_https_redirect' => true]);
        $forced->save();

        (new Apache($this->host))->rebuildConfig();

        $vhost = $this->host->files['/opt/engine/webserver-config/apache/vhosts/alice.test.conf'];
        $this->assertSame(1, substr_count($vhost, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]'), ':80 only');
    }

    public function test_as_the_front_apache_still_renders_every_project(): void
    {
        $docker = $this->domainWithCertificate('bob', 'bob.test', 'crt', ['template' => 'dind']);

        (new Apache($this->host))->rebuildConfig([$docker]);

        $this->assertArrayHasKey('/opt/engine/webserver-config/apache/vhosts/bob.test.conf', $this->host->files);
    }

    public function test_the_litespeed_pair_as_the_front_takes_no_port_from_a_client_header(): void
    {
        $this->domainWithCertificate('alice', 'alice.test', 'pem');

        (new Openlitespeed($this->host))->rebuildConfig();
        (new Litespeed($this->host))->rebuildConfig();

        $this->assertStringNotContainsString('X-Forwarded-Port', $this->host->files['/opt/engine/webserver-config/openlitespeed/vhosts/alice.test.conf']);
        $this->assertStringNotContainsString('X-Forwarded-Port', $this->host->files['/opt/engine/webserver-config/litespeed/vhosts/alice.test.xml']);
    }

    public function test_litespeed_behind_the_front_leaves_docker_projects_out(): void
    {
        $this->domainWithCertificate('alice', 'alice.test', 'pem');
        $this->domainWithCertificate('bob', 'bob.test', 'pem', ['template' => 'dind']);

        (new Openlitespeed($this->host))->placeBehindFront()->rebuildConfig();

        $config = $this->host->files[self::OLS_CONFIG];
        $this->assertStringContainsString('alice.test', $config);
        $this->assertStringNotContainsString('bob.test', $config);
    }

    public function test_the_facade_adds_a_docker_project_domain_to_the_front_only(): void
    {
        $this->facadeState('nginx-proxy', 'apache');
        $docker = $this->domainWithCertificate('bob', 'bob.test', 'crt', ['template' => 'dind']);
        $php = $this->domainWithCertificate('alice', 'alice.test', 'crt');
        $front = $this->createStub(WebserverInterface::class);
        $webserver = new class($this->host, $front) extends Webserver
        {
            public function __construct(System $system, private WebserverInterface $front)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $slug === null || $slug === 'nginx-proxy' ? $this->front : parent::driver($slug);
            }
        };

        $webserver->rebuildDomainConfig($docker);
        $webserver->rebuildDomainConfig($php);

        $this->assertArrayNotHasKey('/opt/engine/webserver-config/apache/vhosts/bob.test.conf', $this->host->files);
        $this->assertArrayHasKey('/opt/engine/webserver-config/apache/vhosts/alice.test.conf', $this->host->files);
    }

    /**
     * On OpenLiteSpeed and LiteSpeed, rendering and restarting the PHP server on each of an issuance's three publishes
     * (challenge on, challenge off, certificate) would answer the panel's Let's Encrypt order 503 although the
     * certificate is issued: the PHP server answers neither ACME nor TLS behind the front.
     */
    public function test_a_certificate_publish_renders_and_reloads_the_front_alone(): void
    {
        foreach (['openlitespeed', 'litespeed', 'apache', 'nginx'] as $phpServer) {
            $this->facadeState('nginx-proxy', $phpServer);
            $php = $this->domainWithCertificate("u{$phpServer}", "{$phpServer}.test", 'pem');
            $front = $this->createMock(WebserverInterface::class);
            $front->expects($this->once())->method('rebuildDomainConfig')->with($php);
            $front->expects($this->once())->method('reload');
            $webserver = new class($this->host, $front) extends Webserver
            {
                public function __construct(System $system, private WebserverInterface $front)
                {
                    parent::__construct($system);
                }

                public function driver(?string $slug = null): WebserverInterface
                {
                    return $slug === null || $slug === 'nginx-proxy' ? $this->front : parent::driver($slug);
                }
            };
            $this->host->journal = [];
            $configsBefore = $this->host->files;

            $webserver->publishCertificate($php);

            $this->assertSame([], $this->host->journal, "{$phpServer}: no restart or reload of the PHP server");
            $this->assertSame($configsBefore, $this->host->files, "{$phpServer}: its configuration is not rendered");
        }
    }

    public function test_a_deleted_domain_leaves_no_vhost_file_with_the_webservers_switched_off(): void
    {
        $this->facadeState('nginx-proxy', 'apache');
        $webserver = new class($this->host, $this->createStub(WebserverInterface::class)) extends Webserver
        {
            public function __construct(System $system, private WebserverInterface $front)
            {
                parent::__construct($system);
            }

            public function driver(?string $slug = null): WebserverInterface
            {
                return $slug === null || $slug === 'nginx-proxy' ? $this->front : parent::driver($slug);
            }
        };
        $journalFrom = count($this->host->journal);

        $webserver->deleteDomainConfig('gone.test');

        $journal = implode("\n", array_slice($this->host->journal, $journalFrom));
        foreach (['nginx/vhosts/gone.test.conf', 'litespeed/vhosts/gone.test.xml', 'openlitespeed/vhosts/gone.test.conf'] as $idle) {
            $this->assertStringContainsString("/opt/engine/webserver-config/{$idle}", $journal, "{$idle} goes even though that webserver is off");
        }
        $this->assertDoesNotMatchRegularExpression('/Control|[Rr]eload|[Rr]estart/', $journal, 'nothing that is off is reloaded');
    }

    public function test_the_render_command_writes_the_php_webserver_only_and_reloads_nothing(): void
    {
        $this->facadeState('nginx-proxy', 'apache');
        $this->domainWithCertificate('alice', 'alice.test', 'crt');
        $this->app->instance(System::class, $this->host);

        $this->artisan('system:php-webserver:render')
            ->expectsOutput('The apache configuration is written.')
            ->assertExitCode(0);

        $this->assertStringContainsString('Listen '.TestNetwork::LOOPBACK.":8098\n", $this->host->files['/opt/engine/webserver-config/apache/httpd.conf']);
        $this->assertArrayHasKey('/opt/engine/webserver-config/apache/vhosts/alice.test.conf', $this->host->files);
        $this->assertArrayNotHasKey('/opt/engine/webserver-config/nginx-proxy/vhosts/alice.test.conf', $this->host->files, 'the proxy server is not touched');
        $this->assertSame([], array_values(array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'Graceful') || str_contains($line, 'Reload'))));
    }

    public function test_the_render_command_has_nothing_to_write_for_account(): void
    {
        $this->facadeState('nginx-proxy', 'account');
        $this->app->instance(System::class, $this->host);

        $this->artisan('system:php-webserver:render')
            ->expectsOutput("The PHP webserver is 'account'; there is no shared PHP webserver to render.")
            ->assertExitCode(0);
        $this->assertArrayNotHasKey('/opt/engine/webserver-config/apache/httpd.conf', $this->host->files);
    }

    public function test_the_details_name_the_stack_and_not_only_the_proxy_server(): void
    {
        $names = [];
        foreach (['account', 'apache', 'nginx', 'openlitespeed', 'litespeed'] as $phpServer) {
            $this->facadeState('nginx-proxy', $phpServer);
            $details = (new Webserver($this->host))->getDetails();
            $names[$phpServer] = $details['name'];
            $this->assertSame('nginx-proxy', $details['slug'], 'the slug stays the proxy server\'s');
        }

        $this->assertSame([
            'account' => 'Nginx + Apache',
            'apache' => 'Nginx + Apache',
            'nginx' => 'Nginx + Nginx',
            'openlitespeed' => 'Nginx + OpenLiteSpeed',
            'litespeed' => 'Nginx + LiteSpeed',
        ], $names);
    }

    /**
     * WebserverDetailsSchema says `metadata` is an object, and a client generated from the spec (or a validator) takes
     * it as one: an empty map must not come out as `"metadata": []`.
     */
    public function test_the_details_metadata_is_a_json_object_when_there_is_nothing_in_it(): void
    {
        foreach (['account', 'apache', 'nginx'] as $phpServer) {
            $this->facadeState('nginx-proxy', $phpServer);
            $details = (new Webserver($this->host))->getDetails();

            $this->assertInstanceOf(\stdClass::class, $details['metadata'], $phpServer);
            $this->assertStringContainsString('"metadata":{}', (string) json_encode($details), $phpServer);
        }

        // LiteSpeed's facts stay the object they were, in the same shape.
        $this->facadeState('nginx-proxy', 'litespeed');
        $details = (new Webserver($this->host))->getDetails();
        $metadata = json_decode((string) json_encode($details), true)['metadata'];
        $this->assertSame(['serial_number', 'web_panel_port', 'web_panel_username'], array_keys($metadata));
        $this->assertSame('7080', $metadata['web_panel_port']);
    }

    private function facadeState(?string $front, ?string $phpServer): void
    {
        (new ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $front);
        (new ReflectionProperty(Webserver::class, 'currentPhpServer'))->setValue(null, $phpServer);
    }

    public function test_an_openlitespeed_reload_removes_the_backups_its_restart_writes(): void
    {
        Bus::fake([RemoveOpenlitespeedConfigBackups::class]);
        config(['queue.default' => 'database']);
        $ols = '/opt/engine/webserver-config/openlitespeed';
        // What `lswsctrl condrestart` leaves (OLS 1.9.5): a copy of every config file.
        foreach (["{$ols}/httpd_config.conf0", "{$ols}/httpd_config.conf.txt", "{$ols}/vhosts/alice.test.conf0"] as $file) {
            $this->host->files[$file] = 'x';
        }

        (new Openlitespeed($this->host))->placeBehindFront()->reload();
        $this->host->files["{$ols}/vhosts/alice.test.conf0"] = 'x';
        (new Openlitespeed($this->host))->restart();

        $journal = implode("\n", $this->host->journal);
        $this->assertMatchesRegularExpression('/condrestart.*\n(.*relativeFilePaths.*\n)+.*removeIfExists.*httpd_config\.conf0/', $journal, 'removed after the restart that wrote them');
        $this->assertMatchesRegularExpression('/fullrestart.*\n(.*relativeFilePaths.*\n)+.*removeIfExists.*vhosts\/alice\.test\.conf0/', $journal);
        // Some are written a moment after lswsctrl returns: each restart looks once more, a little later.
        Bus::assertDispatchedTimes(RemoveOpenlitespeedConfigBackups::class, 2);
        Bus::assertDispatched(RemoveOpenlitespeedConfigBackups::class, static fn (RemoveOpenlitespeedConfigBackups $job): bool => $job->delay !== null);
    }

    public function test_a_sync_queue_gets_no_late_cleanup_it_would_run_at_once(): void
    {
        Bus::fake([RemoveOpenlitespeedConfigBackups::class]);
        config(['queue.default' => 'sync']);

        (new Openlitespeed($this->host))->placeBehindFront()->reload();

        Bus::assertNotDispatched(RemoveOpenlitespeedConfigBackups::class);
    }

    public function test_the_late_cleanup_removes_the_copies_written_after_the_restart(): void
    {
        $late = '/opt/engine/webserver-config/openlitespeed/httpd_config.conf0';
        $this->host->files[$late] = 'x';

        (new RemoveOpenlitespeedConfigBackups)->handle($this->host);

        $this->assertArrayNotHasKey($late, $this->host->files);
        $this->assertArrayHasKey(self::OLS_CONFIG, $this->host->files);
    }

    public function test_an_openlitespeed_domain_delete_removes_its_vhost_file_and_a_render_prunes_stale_ones(): void
    {
        $vhosts = '/opt/engine/webserver-config/openlitespeed/vhosts';
        // On the host double only: the domain about to be deleted, one whose delete left its file behind, and the engine's own.
        foreach (['alice.test.conf', 'bob.test.conf', 'bob.test.conf0', 'gone.test.conf', 'gone.test.conf.txt', 'fallback.conf', 'app-lite-ca.conf'] as $file) {
            $this->host->files["{$vhosts}/{$file}"] = 'x';
        }
        $this->domainWithCertificate('alice', 'alice.test', 'pem');
        $this->domainWithCertificate('bob', 'bob.test', 'pem');

        (new Openlitespeed($this->host))->placeBehindFront()->deleteDomainConfig('bob.test');

        $removals = implode("\n", array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'removeStartingWith')));
        $this->assertStringContainsString("{$vhosts}/bob.test.conf", $removals);
        $this->assertStringContainsString("{$vhosts}/gone.test.conf", $removals);
        foreach (['alice.test.conf', 'fallback.conf', 'app-lite-ca.conf'] as $kept) {
            $this->assertStringNotContainsString("{$vhosts}/{$kept}", $removals);
        }
        $this->assertStringNotContainsString('virtualhost bob.test', $this->host->files[self::OLS_CONFIG]);
    }

    public function test_a_name_already_gone_from_the_database_still_loses_its_openlitespeed_vhost_file(): void
    {
        $vhosts = '/opt/engine/webserver-config/openlitespeed/vhosts';
        $this->host->files["{$vhosts}/gone.test.conf"] = 'x';

        (new Openlitespeed($this->host))->placeBehindFront()->deleteDomainConfig('gone.test');

        $this->assertNotSame([], array_filter($this->host->journal, static fn (string $line): bool => str_contains($line, 'removeStartingWith') && str_contains($line, "{$vhosts}/gone.test.conf")));
    }

    public function test_a_name_with_no_vhost_file_and_no_domain_renders_nothing(): void
    {
        (new Openlitespeed($this->host))->placeBehindFront()->deleteDomainConfig('never.test');

        $this->assertSame([], array_filter($this->host->journal, static fn (string $line): bool => str_starts_with($line, 'put ')));
    }

    public function test_openlitespeed_lists_its_domains_through_the_broker_without_its_own_vhosts(): void
    {
        $vhosts = '/opt/engine/webserver-config/openlitespeed/vhosts';
        foreach (['alice.test.conf', 'alice.test.conf0', 'gone.test.conf', 'fallback.conf', 'app-lite-ca.conf', 'app-lite-aa.conf'] as $file) {
            $this->host->files["{$vhosts}/{$file}"] = 'x';
        }

        // system:domain:cleanup deletes what this lists and is not in the database: the fallback is never one of them.
        $this->assertSame(['alice.test', 'gone.test'], (new Openlitespeed($this->host))->listDomains());
        $this->assertSame([], (new Openlitespeed(new WebserverHostDouble(dirname(base_path()).'/templates', '/opt/empty')))->listDomains(), 'no directory, no domains');
    }

    public function test_the_apache_fallback_sends_every_path_to_one_no_site_has(): void
    {
        (new Apache($this->host))->placeBehindFront()->rebuildConfig([]);
        (new Apache($this->host))->rebuildConfig([]);

        $main = $this->host->files['/opt/engine/webserver-config/apache/httpd.conf'];
        // Rewriting to /404.html served the page itself with a 200; a missing path answers 404 with the same page.
        $this->assertStringContainsString("ErrorDocument 404 /404.html\n    RewriteEngine On\n    RewriteCond %{REQUEST_URI} !^/404\\.html$\n    RewriteRule ^ /.panelalpha-no-site [L]", $main);
        $this->assertSame(2, substr_count($main, 'RewriteRule ^ /.panelalpha-no-site [L]'), 'the :443 fallback too');
        $this->assertStringNotContainsString('RewriteRule ^ /404.html', $main);
    }

    /** @param array<string, string> $userDetails */
    private function domainWithCertificate(string $username, string $name, string $kind, array $userDetails = []): Domain
    {
        $user = $this->makeUser($username, $userDetails, $name);
        $domain = $this->makeMainDomain($user, $name);
        $domain->setDetails(['php_version' => '8.2']);
        $domain->save();
        $certs = $this->host->projectDirPath($username).'/ssl-certs';
        $this->host->files["{$certs}/{$name}.{$kind}"] = $kind;
        $this->host->files["{$certs}/{$name}.key"] = 'key';

        return $domain;
    }
}
