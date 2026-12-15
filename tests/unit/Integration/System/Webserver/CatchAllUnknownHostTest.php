<?php

namespace Tests\Integration\System\Webserver;

use App\Lib\Deploy\Workload\Workload;
use App\Models\Setting;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Apache;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\PanelHostNames;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The catch-all on 80/443 hands the panel only the host's addresses and own names, and answers any other name with the
 * 404 page, so a deleted, renamed or orphaned domain does not answer 200 with the panel's SPA. On every edge server the
 * catch-all forwards the name, kept, to the internal nginx-proxy, whose catch-all is the one that decides.
 */
class CatchAllUnknownHostTest extends TestCase
{
    use InMemoryDatabase;

    private const NGINX = '/opt/engine/webserver-config/nginx';

    private const APACHE = '/opt/engine/webserver-config/apache';

    private const OLS = '/opt/engine/webserver-config/openlitespeed';

    private const LS = '/opt/engine/webserver-config/litespeed';

    private const PROXY = '/opt/engine/webserver-config/nginx-proxy';

    private const GUARD = "if (\$pa_panel_host = 0) {\n                return 404;\n            }";

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'default_ipv6' => TestNetwork::public2(9),
            'cert_domain' => null,
            'modsec' => json_encode(['mode' => 'off', 'enabled_rulesets' => []]),
        ]);
        // What the installer sets for a 2.x panel on the engine (ensure_panel_host_routing).
        config([
            'app.url' => 'https://engine.example.test:2011',
            'env.APP_LITE_PROXY_ENABLED' => true,
            'env.APP_LITE_PROXY_CA_HOST' => 'panel',
            'env.APP_LITE_PROXY_CA_PORT' => 80,
            'env.APP_LITE_PROXY_AA_HOST' => 'panel',
            'env.APP_LITE_PROXY_AA_PORT' => 80,
            'env.APP_LITE_CA_PORT' => null,
            'env.APP_LITE_CA_DOMAIN' => null,
            'env.APP_LITE_AA_DOMAIN' => null,
        ]);
        $templates = dirname(base_path()).'/templates';
        $this->host = new WebserverHostDouble($templates);
        foreach (['webserver-nginx', 'webserver-apache', 'webserver-nginx-proxy', 'virtualHost-nginx-app-lite', 'virtualHost-apache-app-lite', 'virtualHost-nginx-proxy-app-lite'] as $name) {
            if (is_file("{$templates}/{$name}.blade.php")) {
                $this->host->files["/opt/engine/templates/{$name}.blade.php"] = (string) file_get_contents("{$templates}/{$name}.blade.php");
            }
        }
        $this->host->files[self::OLS.'/httpd_config.conf'] = "serverName engine\n\nextProcessorListPlaceholder\n";
        $this->host->files[self::LS.'/httpd_config.xml'] = "<?xml version=\"1.0\"?>\n<httpServerConfig>\n  <listenerList>\n  </listenerList>\n  <extProcessorList>\n  </extProcessorList>\n  <virtualHostList>\n  </virtualHostList>\n</httpServerConfig>\n";
        putenv('PA_ROOT_LOCAL_ROOTS={"engine":"/opt/engine"}');
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    // nginx-proxy, the front and the internal one

    public function test_the_front_nginx_proxy_hands_the_panel_only_the_hosts_addresses_and_names(): void
    {
        $this->currentWebserver('nginx-proxy');

        (new NginxProxy($this->host))->rebuildConfig([]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $map = $this->panelHostMap($main);
        $this->assertStringContainsString('default 0;', $map);
        // Any IPv4 or bracketed IPv6 literal: the bare address, behind NAT too.
        $this->assertStringContainsString('"~^[0-9]{1,3}(\.[0-9]{1,3}){3}$" 1;', $map);
        $this->assertStringContainsString('"~^\[[0-9a-f:.]+\]$" 1;', $map);
        $this->assertStringContainsString('"localhost" 1;', $map);
        $this->assertStringContainsString('"engine.example.test" 1;', $map);
        $this->assertStringContainsString('"'.str_replace('.', '-', TestNetwork::DOCUMENTATION_2).'.panelalpha.direct" 1;', $map);

        // Both default servers, 80 and 443, refuse any other name before they proxy, and keep the 404 page.
        $this->assertSame(2, substr_count($main, 'proxy_pass http://$fallbackproxyhost:80;'));
        $this->assertGuardBeforeEveryPanelProxy($main);
        $this->assertSame(2, substr_count($main, "location = /404.html {"));
    }

    public function test_the_internal_nginx_proxy_behind_an_edge_decides_the_same_on_its_loopback_listener(): void
    {
        $this->currentWebserver('nginx-proxy');

        (new NginxProxy($this->host))->internal()->rebuildConfig([]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8099 default_server;', $main);
        $this->assertStringContainsString('"engine.example.test" 1;', $this->panelHostMap($main));
        $this->assertSame(1, substr_count($main, 'proxy_pass http://$fallbackproxyhost:80;'));
        $this->assertGuardBeforeEveryPanelProxy($main);
    }

    public function test_cert_domain_is_the_engines_name_instead_of_the_address_zone(): void
    {
        $this->currentWebserver('nginx-proxy');
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2, 'cert_domain' => 'Host.Example.Test']);

        (new NginxProxy($this->host))->rebuildConfig([]);

        $map = $this->panelHostMap($this->host->files[self::PROXY.'/nginx.conf']);
        $this->assertStringContainsString('"host.example.test" 1;', $map);
        $this->assertStringNotContainsString('panelalpha.direct', $map);
    }

    public function test_without_the_panel_route_the_catch_all_answers_404_and_names_no_map(): void
    {
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
        $this->currentWebserver('nginx-proxy');

        (new NginxProxy($this->host))->rebuildConfig([]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        // nginx refuses a config that reads a variable nothing defines.
        $this->assertStringNotContainsString('$pa_panel_host', $main);
        $this->assertStringNotContainsString('$fallbackproxyhost', $main);
        $this->assertSame(2, preg_match_all('/location \/ \{\s+return 404;/', $main));
    }

    public function test_the_engines_names_send_a_visitor_to_the_panel_once_it_has_its_own_name(): void
    {
        Setting::setRuntimeSettings(['cert_domain' => 'host.example.test']);
        $panel = $this->makeUser('panel', ['template' => 'dind'], 'cp2.example.com');
        $this->makeMainDomain($panel, 'cp2.example.com');
        $this->currentWebserver('nginx-proxy');

        (new NginxProxy($this->host))->rebuildConfig([]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $map = $this->panelHostMap($main);
        // The server's own name and the engine's APP_URL host, where the panel was before Change Domain moved it.
        $this->assertStringContainsString('"host.example.test" 2;', $map);
        $this->assertStringContainsString('"engine.example.test" 2;', $map);
        // An address and localhost still show the panel, as in 1.X.
        $this->assertStringContainsString('"localhost" 1;', $map);
        $this->assertStringContainsString('"~^[0-9]{1,3}(\.[0-9]{1,3}){3}$" 1;', $map);
        $this->assertSame(2, substr_count($main, "if (\$pa_panel_host = 2) {\n                return 302 https://cp2.example.com\$request_uri;\n            }"));
        $this->assertGuardBeforeEveryPanelProxy($main);

        $this->currentWebserver('nginx');
        (new Nginx($this->host))->rebuildConfig([]);
        $front = $this->host->files[self::NGINX.'/nginx.conf'];
        $this->assertStringContainsString('"engine.example.test" 2;', $this->panelHostMap($front));
        $this->assertSame(2, substr_count($front, 'return 302 https://cp2.example.com$request_uri;'));
    }

    public function test_a_panel_served_on_the_address_alone_sends_no_one_to_its_reserved_name(): void
    {
        Setting::setRuntimeSettings(['cert_domain' => 'host.example.test']);
        // Its name is only reserved: the engine generated it, and the panel has no main domain row.
        $this->makeUser('panel', ['template' => 'dind', Workload::DETAIL_HOST_ADDRESS_ONLY => true], 'panel.198-51-100-10.panelalpha.direct');
        $this->currentWebserver('nginx-proxy');

        (new NginxProxy($this->host))->rebuildConfig([]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $map = $this->panelHostMap($main);
        $this->assertStringContainsString('"host.example.test" 1;', $map, 'the engine\'s names show the panel');
        $this->assertStringNotContainsString('return 302', $main);
        $this->assertStringNotContainsString('panelalpha.direct', $main);
    }

    public function test_the_panels_own_url_and_addresses_are_never_redirected(): void
    {
        $names = ['localhost', 'engine.example.test', TestNetwork::DOCUMENTATION_1, 'cp.example.com'];

        $this->assertSame(['engine.example.test'], PanelHostNames::redirected($names, 'https://CP.example.com:8444'));
        $this->assertSame([], PanelHostNames::redirected($names, null), 'no panel URL: every name shows the panel, as before');
        $this->assertSame([], PanelHostNames::redirected($names, 'https://cp.example.com/$x; return 200'), 'nothing that could break out of the directive');
    }

    // nginx as the front or the edge

    public function test_nginx_as_the_front_decides_itself(): void
    {
        $this->currentWebserver('nginx');

        (new Nginx($this->host))->rebuildConfig([]);

        $main = $this->host->files[self::NGINX.'/nginx.conf'];
        $this->assertStringContainsString('"engine.example.test" 1;', $this->panelHostMap($main));
        $this->assertGuardBeforeEveryPanelProxy($main);
    }

    public function test_nginx_as_the_edge_leaves_the_name_to_the_internal_proxy(): void
    {
        $this->currentWebserver('nginx');

        (new Nginx($this->host))->edge()->rebuildConfig([]);

        $main = $this->host->files[self::NGINX.'/nginx.conf'];
        // One code path decides: the edge forwards every name, kept, to the internal nginx-proxy.
        $this->assertStringNotContainsString('$pa_panel_host', $main);
        $this->assertStringContainsString('proxy_set_header Host $http_host;', $main);
        $this->assertStringContainsString('proxy_pass http://$fallbackproxyhost:8099;', $main);
    }

    public function test_nginx_behind_nginx_proxy_has_no_panel_route(): void
    {
        $this->currentWebserver('nginx-proxy');

        (new Nginx($this->host))->placeBehindFront()->rebuildConfig([]);

        $main = $this->host->files[self::NGINX.'/nginx.conf'];
        $this->assertStringNotContainsString('$pa_panel_host', $main);
        $this->assertStringNotContainsString('$fallbackproxyhost', $main);
    }

    // the other edge servers

    public function test_the_apache_edge_catch_all_forwards_the_name_kept_to_the_internal_proxy(): void
    {
        $this->currentWebserver('apache');

        (new Apache($this->host))->edge()->rebuildConfig([]);

        $main = $this->host->files[self::APACHE.'/httpd.conf'];
        $this->assertStringContainsString('ProxyPreserveHost On', $main);
        $this->assertStringContainsString('ProxyPass        / http://'.TestNetwork::LOOPBACK.':8099/', $main);
        $this->assertStringNotContainsString('ServerAlias *', $main);
    }

    /** @return iterable<string, array{string, class-string, string, string}> */
    public static function liteSpeedEdges(): iterable
    {
        yield 'openlitespeed' => ['openlitespeed', Openlitespeed::class, self::OLS.'/vhosts/fallback.conf', 'handler                 proxy-nginx-proxy'];
        yield 'litespeed' => ['litespeed', Litespeed::class, self::LS.'/vhosts/fallback.xml', '<handler>proxy-nginx-proxy</handler>'];
    }

    /** @param class-string $driver */
    #[DataProvider('liteSpeedEdges')]
    public function test_a_litespeed_edge_catch_all_proxies_every_name_to_the_internal_proxy(string $slug, string $driver, string $fallback, string $handler): void
    {
        $this->currentWebserver($slug);

        (new $driver($this->host))->edge()->rebuildConfig([]);

        // The listeners map `fallback *` to this vhost, and its one context hands the request, Host kept, to the
        // internal nginx-proxy: no document root of its own answers a name with a page.
        $this->assertStringContainsString($handler, $this->host->files[$fallback]);
    }

    // the names

    public function test_only_host_names_are_listed_once_and_lowercased(): void
    {
        $dashed = str_replace('.', '-', TestNetwork::DOCUMENTATION_3).'.panelalpha.direct';
        $this->assertSame(
            ['localhost', 'engine.example.test', $dashed],
            PanelHostNames::of('https://Engine.Example.Test.:2011/', null, TestNetwork::DOCUMENTATION_3)
        );
        $this->assertSame(['localhost', 'host.example.test'], PanelHostNames::of('https://host.example.test', 'HOST.example.test', TestNetwork::DOCUMENTATION_3));
        // A value that is no host name never reaches the nginx config.
        $this->assertSame(['localhost'], PanelHostNames::of('https://[2001:db8::1]:2011', 'evil.test" 1; } server { #', null));
        $this->assertSame(['localhost'], PanelHostNames::of('', null, 'not-an-address'));
    }

    // helpers

    private function currentWebserver(?string $slug): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $slug);
    }

    private function panelHostMap(string $conf): string
    {
        $this->assertSame(1, preg_match('/map \$host \$pa_panel_host \{(.*?)\n    \}/s', $conf, $m), 'the catch-all\'s host map');

        return $m[1];
    }

    /** Every location that proxies to the panel refuses an unknown name first. */
    private function assertGuardBeforeEveryPanelProxy(string $conf): void
    {
        $count = preg_match_all('/location \/ \{(.*?)\n        \}/s', $conf, $locations);
        $proxies = 0;
        foreach ($locations[1] as $location) {
            if (! str_contains($location, 'proxy_pass http://$fallbackproxyhost')) {
                continue;
            }
            $proxies++;
            $guard = strpos($location, self::GUARD);
            $this->assertNotFalse($guard, 'a panel location without the host check');
            $this->assertLessThan(strpos($location, 'proxy_pass'), $guard);
        }
        $this->assertGreaterThan(0, $count);
        $this->assertGreaterThan(0, $proxies);
    }
}
