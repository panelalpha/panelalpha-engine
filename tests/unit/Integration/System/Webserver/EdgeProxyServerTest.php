<?php

namespace Tests\Integration\System\Webserver;

use App\Models\Domain;
use App\Models\ProxyRule;
use App\Models\Setting;
use App\Models\User;
use App\System\Services\Webserver;
use App\System\Services\Webserver\Apache;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Nginx;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\Openlitespeed;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Edge mode against an in-memory host: a customer's webserver at the edge on 80/443, one generic vhost per Docker
 * project and one for the panel forwarding to nginx-proxy on loopback, and nginx-proxy itself in internal mode
 * for those Docker projects only.
 */
class EdgeProxyServerTest extends TestCase
{
    use InMemoryDatabase;

    private const NGINX = '/opt/engine/webserver-config/nginx';

    private const APACHE = '/opt/engine/webserver-config/apache';

    private const OLS = '/opt/engine/webserver-config/openlitespeed';

    private const LS = '/opt/engine/webserver-config/litespeed';

    private const PROXY = '/opt/engine/webserver-config/nginx-proxy';

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'default_ipv6' => TestNetwork::public2(9),
            'modsec' => json_encode(['mode' => 'on', 'enabled_rulesets' => []]),
        ]);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
        $templates = dirname(base_path()).'/templates';
        $this->host = new WebserverHostDouble($templates);
        foreach (['webserver-nginx', 'webserver-apache', 'webserver-nginx-proxy', 'virtualHost-nginx-app-lite', 'virtualHost-apache-app-lite'] as $name) {
            $this->host->files["/opt/engine/templates/{$name}.blade.php"] = (string) file_get_contents("{$templates}/{$name}.blade.php");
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

    // ---------------------------------------------------------------- edge vhosts per server

    public function test_an_nginx_edge_vhost_forwards_any_path_to_the_internal_proxy_with_tls_and_the_visitor(): void
    {
        $this->currentWebserver('nginx');
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key']);

        (new Nginx($this->host))->edge()->createDomainConfig($domain);

        $vhost = $this->host->files[self::NGINX.'/vhosts/shop.test.conf'];
        // TLS with the project's own certificate, the same files nginx-proxy holds.
        $this->assertStringContainsString("listen {$this->address()}:443 ssl;", $vhost);
        $this->assertStringContainsString('http2 on;', $vhost);
        $this->assertStringContainsString('ssl_certificate '.$this->projectDir('shop').'/ssl-certs/shop.test.pem;', $vhost);
        $this->assertStringContainsString('ssl_certificate_key '.$this->projectDir('shop').'/ssl-certs/shop.test.key;', $vhost);
        // Everything, and only one location: no per-path WebSocket section to get wrong.
        $this->assertStringContainsString('proxy_pass http://'.TestNetwork::LOOPBACK.':8099;', $vhost);
        // One proxying location for every path on each listener; nothing per path, so no WebSocket section can name
        // the wrong host.
        $this->assertSame(2, substr_count($vhost, 'proxy_pass http://'.TestNetwork::LOOPBACK.':8099;'));
        $this->assertStringNotContainsString('location /ws', $vhost);
        $this->assertStringNotContainsString('socket.io', $vhost);
        $this->assertStringContainsString('proxy_http_version 1.1;', $vhost);
        $this->assertStringContainsString('proxy_set_header Upgrade $http_upgrade;', $vhost);
        $this->assertStringContainsString('proxy_set_header Connection $pa_connection_upgrade;', $vhost);
        $this->assertStringContainsString('set $pa_connection_upgrade upgrade;', $vhost);
        // What the internal nginx-proxy routes and reports with.
        $this->assertStringContainsString('proxy_set_header Host $host;', $vhost);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Proto $scheme;', $vhost);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Host $host;', $vhost);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Port $server_port;', $vhost);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-For ', $vhost);
        $this->assertStringContainsString('proxy_buffering off;', $vhost);
        $this->assertStringContainsString('proxy_read_timeout 3600s;', $vhost);
        // :80 serves the app over HTTP, as nginx-proxy's own :80 does while the domain does not force HTTPS.
        $this->assertStringNotContainsString('return 301', $vhost);
    }

    public function test_an_edge_vhost_without_a_certificate_still_serves_the_app_on_port_80(): void
    {
        $this->currentWebserver('nginx');
        $domain = $this->dockerDomain('shop', 'shop.test', []);

        (new Nginx($this->host))->edge()->createDomainConfig($domain);

        $vhost = $this->host->files[self::NGINX.'/vhosts/shop.test.conf'];
        // No TLS vhost to send the visitor to, so no redirect to one: :80 is where the app answers until it has one.
        $this->assertStringNotContainsString(' ssl;', $vhost);
        $this->assertStringNotContainsString('return 301', $vhost);
        $this->assertSame(1, substr_count($vhost, 'proxy_pass http://'.TestNetwork::LOOPBACK.':8099;'));
        $this->assertStringContainsString('proxy_set_header Connection $pa_connection_upgrade;', $vhost);
    }

    public function test_an_nginx_edge_vhost_redirects_port_80_when_the_domain_forces_https(): void
    {
        $this->currentWebserver('nginx');
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key'], ['force_https_redirect' => true]);
        $this->host->files['/opt/engine/data/webserver/acme-challenges/shop.test/token'] = 'token.content';

        (new Nginx($this->host))->edge()->createDomainConfig($domain);

        $vhost = $this->host->files[self::NGINX.'/vhosts/shop.test.conf'];
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $vhost);
        // The challenge still answers on :80; only the TLS listener proxies.
        $this->assertStringContainsString('location ^~ /.well-known/acme-challenge/ {', $vhost);
        $this->assertSame(1, substr_count($vhost, 'proxy_pass http://'.TestNetwork::LOOPBACK.':8099;'));
    }

    public function test_an_apache_edge_vhost_redirects_port_80_only_when_the_domain_forces_https(): void
    {
        $this->currentWebserver('apache');
        $this->host->files['/opt/engine/data/webserver/acme-challenges/shop.test/token'] = 'token.content';
        $forced = $this->dockerDomain('shop', 'shop.test', ['crt', 'key'], ['force_https_redirect' => true]);
        $plain = $this->dockerDomain('blog', 'blog.test', ['crt', 'key']);

        (new Apache($this->host))->edge()->createDomainConfig($forced);
        (new Apache($this->host))->edge()->createDomainConfig($plain);

        $forcedVhost = $this->host->files[self::APACHE.'/vhosts/shop.test.conf'];
        $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/', $forcedVhost);
        $this->assertStringContainsString('RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]', $forcedVhost);
        $this->assertSame(1, substr_count($forcedVhost, 'ProxyPass        / http://'));

        $plainVhost = $this->host->files[self::APACHE.'/vhosts/blog.test.conf'];
        $this->assertStringNotContainsString('R=301', $plainVhost);
        $this->assertSame(2, substr_count($plainVhost, 'ProxyPass        / http://'.TestNetwork::LOOPBACK.':8099/ upgrade=websocket'));
        // The plain listener says so upstream, so the app does not build https:// links for an http:// visitor.
        $this->assertStringContainsString('RequestHeader set X-Forwarded-Proto "http"', $plainVhost);
        $this->assertStringContainsString('RequestHeader set X-Forwarded-Port  "80"', $plainVhost);
    }

    public function test_a_litespeed_pair_edge_vhost_redirects_plain_http_only_when_the_domain_forces_https(): void
    {
        $this->currentWebserver('openlitespeed');
        $this->host->files['/opt/engine/data/webserver/acme-challenges/shop.test/token'] = 'token.content';
        $forced = $this->dockerDomain('shop', 'shop.test', ['pem', 'key'], ['force_https_redirect' => true]);
        $plain = $this->dockerDomain('blog', 'blog.test', ['pem', 'key']);

        (new Openlitespeed($this->host))->edge()->rebuildConfig([$forced, $plain]);

        $forcedVhost = $this->host->files[self::OLS.'/vhosts/shop.test.conf'];
        $this->assertStringContainsString('RewriteCond %{HTTPS} !on', $forcedVhost);
        $this->assertStringContainsString('RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/', $forcedVhost);
        $this->assertStringContainsString('RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]', $forcedVhost);
        $this->assertStringNotContainsString('R=301', $this->host->files[self::OLS.'/vhosts/blog.test.conf']);

        $this->currentWebserver('litespeed');
        (new Litespeed($this->host))->edge()->rebuildConfig([$forced, $plain]);

        $forcedXml = $this->host->files[self::LS.'/vhosts/shop.test.xml'];
        $this->assertStringContainsString("<rules>\nRewriteCond %{HTTPS} !on\n", $forcedXml);
        $this->assertStringContainsString('RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]', $forcedXml);
        $this->assertStringNotContainsString('<rewrite>', $this->host->files[self::LS.'/vhosts/blog.test.xml']);
    }

    public function test_an_edge_vhost_answers_the_acme_challenge_from_the_engine_store(): void
    {
        $this->currentWebserver('nginx');
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key']);
        $this->host->files['/opt/engine/data/webserver/acme-challenges/shop.test/token'] = 'token.content';

        (new Nginx($this->host))->edge()->createDomainConfig($domain);

        $vhost = $this->host->files[self::NGINX.'/vhosts/shop.test.conf'];
        $this->assertStringContainsString('location ^~ /.well-known/acme-challenge/ {', $vhost);
        $this->assertStringContainsString('alias /opt/engine/data/webserver/acme-challenges/shop.test/;', $vhost);
        $this->assertStringContainsString('default_type text/plain;', $vhost);
    }

    public function test_an_edge_php_site_vhost_is_the_front_one(): void
    {
        $this->currentWebserver('nginx');
        $domain = $this->phpDomain('alice', 'alice.test', ['pem', 'key']);

        (new Nginx($this->host))->edge()->createDomainConfig($domain);

        $vhost = $this->host->files[self::NGINX.'/vhosts/alice.test.conf'];
        $this->assertStringContainsString('fastcgi_pass $userhost:9082;', $vhost);
        $this->assertStringNotContainsString(TestNetwork::LOOPBACK.':8099', $vhost);
    }

    public function test_a_php_site_on_an_nginx_edge_honours_force_https_and_its_redirect_url(): void
    {
        $this->currentWebserver('nginx');
        $forced = $this->phpDomain('alice', 'alice.test', ['pem', 'key'], ['force_https_redirect' => true]);
        $moved = $this->phpDomain('bob', 'bob.test', ['pem', 'key'], ['redirect_enabled' => true, 'redirect_url' => 'https://example.test/new?a=1&b=2']);
        $plain = $this->phpDomain('carol', 'carol.test', ['pem', 'key']);

        foreach ([$forced, $moved, $plain] as $domain) {
            (new Nginx($this->host))->edge()->createDomainConfig($domain);
        }

        $forcedVhost = $this->host->files[self::NGINX.'/vhosts/alice.test.conf'];
        $this->assertSame(1, substr_count($forcedVhost, 'return 301 https://$host$request_uri;'), 'only :80 redirects');
        $movedVhost = $this->host->files[self::NGINX.'/vhosts/bob.test.conf'];
        $this->assertSame(2, substr_count($movedVhost, 'return 301 "https://example.test/new?a=1&b=2";'), 'both listeners');
        $this->assertStringNotContainsString('return 301', $this->host->files[self::NGINX.'/vhosts/carol.test.conf']);
    }

    public function test_a_php_site_on_an_apache_edge_honours_force_https_and_its_redirect_url(): void
    {
        $this->currentWebserver('apache');
        $forced = $this->phpDomain('alice', 'alice.test', ['crt', 'key'], ['force_https_redirect' => true]);
        $moved = $this->phpDomain('bob', 'bob.test', ['crt', 'key'], ['redirect_enabled' => true, 'redirect_url' => 'https://example.test/new?a=1&b=2']);
        $plain = $this->phpDomain('carol', 'carol.test', ['crt', 'key']);

        foreach ([$forced, $moved, $plain] as $domain) {
            (new Apache($this->host))->edge()->createDomainConfig($domain);
        }

        $forcedVhost = $this->host->files[self::APACHE.'/vhosts/alice.test.conf'];
        $this->assertSame(1, substr_count($forcedVhost, 'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]'));
        $this->assertStringContainsString("RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/\n    RewriteRule ^ https://", $forcedVhost);
        $movedVhost = $this->host->files[self::APACHE.'/vhosts/bob.test.conf'];
        $this->assertStringContainsString('RedirectMatch 301 "^/(?!\.well-known/acme-challenge/)" "https://example.test/new?a=1&b=2"', $movedVhost);
        $this->assertStringContainsString('RedirectMatch 301 "^/" "https://example.test/new?a=1&b=2"', $movedVhost);
        $plainVhost = $this->host->files[self::APACHE.'/vhosts/carol.test.conf'];
        $this->assertStringNotContainsString('R=301,L]', str_replace('RewriteRule ^ /phpmyadmin/ [R=301,L]', '', $plainVhost));
        $this->assertStringNotContainsString('RedirectMatch 301', $plainVhost);
    }

    public function test_a_php_site_on_a_litespeed_pair_edge_honours_force_https_and_its_redirect_url(): void
    {
        $forced = $this->phpDomain('alice', 'alice.test', ['pem', 'key'], ['force_https_redirect' => true]);
        $moved = $this->phpDomain('bob', 'bob.test', ['pem', 'key'], ['redirect_enabled' => true, 'redirect_url' => 'https://example.test/new%20page?a=1&b=2']);
        $plain = $this->phpDomain('carol', 'carol.test', ['pem', 'key']);

        $this->currentWebserver('openlitespeed');
        (new Openlitespeed($this->host))->edge()->rebuildConfig([$forced, $moved, $plain]);
        $ols = fn (string $name): string => $this->host->files[self::OLS."/vhosts/{$name}.conf"];
        $this->assertStringContainsString("  RewriteCond %{HTTPS} !on\n  RewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/\n  RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]", $ols('alice.test'));
        // A % is escaped, or the rewrite engine reads %2 as a backreference (checked on OpenLiteSpeed 1.9).
        $this->assertStringContainsString('  RewriteRule ^ https://example.test/new\\%20page?a=1&b=2 [R=301,L]', $ols('bob.test'));
        $this->assertStringNotContainsString('RewriteCond %{HTTPS} !on', $ols('carol.test'));
        $this->assertStringNotContainsString('example.test', $ols('carol.test'));

        $this->currentWebserver('litespeed');
        (new Litespeed($this->host))->edge()->rebuildConfig([$forced, $moved, $plain]);
        $ls = fn (string $name): string => $this->host->files[self::LS."/vhosts/{$name}.xml"];
        $this->assertStringContainsString("RewriteCond %{HTTPS} !on\nRewriteCond %{REQUEST_URI} !^/\\.well-known/acme-challenge/\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]", $ls('alice.test'));
        // XML: the query string's & is escaped.
        $this->assertStringContainsString('RewriteRule ^ https://example.test/new\\%20page?a=1&amp;b=2 [R=301,L]', $ls('bob.test'));
        $this->assertStringNotContainsString('RewriteCond %{HTTPS} !on', $ls('carol.test'));
    }

    public function test_a_redirect_url_with_config_metacharacters_is_not_rendered_on_an_edge(): void
    {
        $this->currentWebserver('apache');
        $domain = $this->phpDomain('bob', 'bob.test', ['crt', 'key'], ['redirect_enabled' => true, 'redirect_url' => 'https://example.test/" env=x']);

        (new Apache($this->host))->edge()->createDomainConfig($domain);

        $this->assertStringNotContainsString('RedirectMatch 301', $this->host->files[self::APACHE.'/vhosts/bob.test.conf']);
    }

    public function test_an_apache_edge_vhost_relays_the_upgrade_on_any_path_and_keeps_the_host(): void
    {
        $this->currentWebserver('apache');
        $domain = $this->dockerDomain('shop', 'shop.test', ['crt', 'key', 'ca']);

        (new Apache($this->host))->edge()->createDomainConfig($domain);

        $vhost = $this->host->files[self::APACHE.'/vhosts/shop.test.conf'];
        // The account's own address, as its PHP vhost binds: Apache would answer a request on that address from
        // another listener group, so a `*` vhost would never match.
        $this->assertStringContainsString('<VirtualHost', $vhost);
        $this->assertStringContainsString($this->address().':443', $vhost);
        $this->assertStringNotContainsString('<VirtualHost *:443>', $vhost);
        $this->assertStringContainsString('SSLCertificateFile '.$this->projectDir('shop').'/ssl-certs/shop.test.crt', $vhost);
        $this->assertStringContainsString('SSLCertificateKeyFile '.$this->projectDir('shop').'/ssl-certs/shop.test.key', $vhost);
        // upgrade=websocket is what makes one generic ProxyPass carry the upgrade on any path (Apache 2.4.47+).
        $this->assertStringContainsString('ProxyPass        / http://'.TestNetwork::LOOPBACK.':8099/ upgrade=websocket flushpackets=on', $vhost);
        $this->assertStringContainsString('ProxyPassReverse / http://'.TestNetwork::LOOPBACK.':8099/', $vhost);
        $this->assertStringContainsString('ProxyPreserveHost On', $vhost);
        $this->assertStringContainsString('RequestHeader set X-Forwarded-Proto "https"', $vhost);
        $this->assertStringContainsString('RequestHeader set X-Forwarded-Host  "shop.test"', $vhost);
        $this->assertStringContainsString('RequestHeader set X-Forwarded-Port  "443"', $vhost);
    }

    public function test_an_apache_edge_has_the_panel_catch_all_first_and_no_wildcard_fallback(): void
    {
        $this->currentWebserver('apache');
        $this->host->files[self::APACHE.'/vhosts/app-lite.conf'] = 'left from the app proxy';
        $shop = $this->dockerDomain('shop', 'abc.test', ['crt', 'key']);

        (new Apache($this->host))->edge()->rebuildConfig([$shop]);

        $main = $this->host->files[self::APACHE.'/httpd.conf'];
        $catchAll = strpos($main, 'ProxyPass        / http://'.TestNetwork::LOOPBACK.':8099/ upgrade=websocket');
        $sites = strpos($main, 'IncludeOptional conf.d/*.conf');
        // Apache gives an unmatched name (the bare IP, the panel) to the first vhost of the address, and a vhost file
        // named after a domain can sort before any other file: the catch-all is in httpd.conf, ahead of them all.
        $this->assertNotFalse($catchAll);
        $this->assertNotFalse($sites);
        $this->assertLessThan($sites, $catchAll);
        $this->assertStringContainsString($this->address().':80', $main);
        $this->assertStringContainsString($this->address().':443', $main);
        $this->assertStringContainsString('SSLCertificateFile', $main);
        // A vhost that claims every name would win over the catch-all whatever the order.
        $this->assertStringNotContainsString('ServerAlias *', $main);
        $this->assertStringNotContainsString('.panelalpha-no-site', $main);
        $this->assertArrayNotHasKey(self::APACHE.'/vhosts/app-lite.conf', $this->host->files);
        $this->assertArrayHasKey(self::APACHE.'/vhosts/abc.test.conf', $this->host->files);
    }

    public function test_an_apache_on_443_lets_a_client_without_sni_reach_a_site_with_its_own_certificate(): void
    {
        $this->currentWebserver('apache');
        $shop = $this->dockerDomain('shop', 'abc.test', ['crt', 'key']);
        (new Apache($this->host))->edge()->rebuildConfig([$shop]);
        $edge = $this->host->files[self::APACHE.'/httpd.conf'];

        (new Apache($this->host))->rebuildConfig([]);
        $front = $this->host->files[self::APACHE.'/httpd.conf'];

        // The relay's handshake (no SNI) gets the catch-all's certificate and its Host another vhost's: Apache's
        // default `secure` policy answers that with 421 Misdirected Request.
        foreach (['edge' => $edge, 'front' => $front] as $mode => $main) {
            $this->assertMatchesRegularExpression(
                '~<IfModule ssl_module>.*<IfDirective SSLVHostSNIPolicy>\s*SSLVHostSNIPolicy authonly\s*</IfDirective>.*</IfModule>~s',
                $main,
                $mode
            );
            $this->assertStringNotContainsString('SSLVHostSNIPolicy insecure', $main, $mode);
        }
    }

    public function test_apache_as_nginx_proxys_php_server_keeps_its_fallback(): void
    {
        (new Apache($this->host))->placeBehindFront()->rebuildConfig([]);

        $main = $this->host->files[self::APACHE.'/httpd.conf'];
        $this->assertStringContainsString('ServerAlias *', $main);
        $this->assertStringNotContainsString(':8099/', $main);
        // Plain HTTP on loopback: no TLS, so no SNI policy either.
        $this->assertStringNotContainsString('SSLVHostSNIPolicy', $main);
    }

    public function test_an_openlitespeed_edge_vhost_has_the_two_generic_entries_and_the_access_control(): void
    {
        $this->currentWebserver('openlitespeed');
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key']);
        $this->host->files['/opt/engine/data/webserver/acme-challenges/shop.test/token'] = 'token.content';
        // What a phase as the shared PHP server behind the front left (with the key OpenLiteSpeed never read).
        $this->host->files[self::OLS.'/httpd_config.conf'] .= "\n# panelalpha-cloudflare-realip-begin\nserver {\n  useIpInProxy 2\n}\n"
            ."accessControl {\n  allow ALL, ".TestNetwork::LOOPBACK."T\n}\n# panelalpha-cloudflare-realip-end\n";

        (new Openlitespeed($this->host))->edge()->rebuildConfig([$domain]);

        $vhost = $this->host->files[self::OLS.'/vhosts/shop.test.conf'];
        $this->assertStringContainsString("accessControl  {\n  allow                   *\n}", $vhost);
        $this->assertStringContainsString("context / {\n  type                    proxy\n  handler                 proxy-nginx-proxy", $vhost);
        $this->assertStringContainsString("websocket / {\n  address                 ".TestNetwork::LOOPBACK.':8099', $vhost);
        $this->assertStringContainsString('context /.well-known/acme-challenge/ {', $vhost);
        $this->assertStringContainsString('allowBrowse             1', $vhost);
        $this->assertStringContainsString('vhssl  {', $vhost);
        $this->assertStringContainsString($this->projectDir('shop').'/ssl-certs/shop.test.pem', $vhost);

        // The proxy external app the vhost names, and the panel the listeners send everything else to.
        $main = $this->host->files[self::OLS.'/httpd_config.conf'];
        $this->assertStringContainsString('extprocessor proxy-nginx-proxy {', $main);
        $this->assertStringContainsString('address                 http://'.TestNetwork::LOOPBACK.':8099', $main);
        $panel = $this->host->files[self::OLS.'/vhosts/fallback.conf'];
        $this->assertStringContainsString('handler                 proxy-nginx-proxy', $panel);
        $this->assertStringContainsString('websocket / {', $panel);
        // A client's own X-Forwarded-For never reaches the internal proxy, which trusts it from loopback: only the peer
        // OpenLiteSpeed accepted, on 80 and 443 alike (one vhost serves both), for a project and for the panel. The
        // internal proxy writes X-Real-IP itself.
        $dropped = "  extraHeaders            <<<END_extraHeaders\nRequestHeader unset X-Forwarded-For\nRequestHeader unset X-Real-IP\n  END_extraHeaders\n}";
        $this->assertStringContainsString("handler                 proxy-nginx-proxy\n  addDefaultCharset       off\n".$dropped, $vhost);
        $this->assertStringContainsString("handler                 proxy-nginx-proxy\n  addDefaultCharset       off\n".$dropped, $panel);
        // The listener maps the project's name to its vhost.
        $this->assertStringContainsString('map shop.test shop.test', $main);
        // And the edge believes no forwarded address: PHP's REMOTE_ADDR and the peer above are the connection's own,
        // also for a request from one of the server's addresses, which OpenLiteSpeed trusts when nothing is set.
        $this->assertStringContainsString("useIpInProxyHeader 0\naccessControl {\n  allow ALL\n}", $main);
        $this->assertStringNotContainsString('useIpInProxy ', $main);
        $this->assertStringNotContainsString(TestNetwork::LOOPBACK.'T', $main);
        $this->assertSame(1, substr_count($main, 'accessControl'));
    }

    public function test_a_litespeed_edge_vhost_is_the_same_pair_in_xml(): void
    {
        $this->currentWebserver('litespeed');
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key']);

        (new Litespeed($this->host))->edge()->rebuildConfig([$domain]);

        $vhost = $this->host->files[self::LS.'/vhosts/shop.test.xml'];
        $this->assertStringContainsString('<uri>/</uri>', $vhost);
        $this->assertStringContainsString('<type>proxy</type>', $vhost);
        $this->assertStringContainsString('<handler>proxy-nginx-proxy</handler>', $vhost);
        $this->assertStringContainsString('<websocketList>', $vhost);
        $this->assertStringContainsString('<address>'.TestNetwork::LOOPBACK.':8099</address>', $vhost);
        $this->assertStringContainsString('<allow>*</allow>', $vhost);
        $this->assertStringContainsString('<vhssl>', $vhost);
        $dropped = "<extraHeaders>RequestHeader unset X-Forwarded-For\nRequestHeader unset X-Real-IP</extraHeaders>\n    </context>";
        $this->assertStringContainsString($dropped, $vhost, 'a client\'s forwarded headers stop at the edge');
        $this->assertStringContainsString($dropped, $this->host->files[self::LS.'/vhosts/fallback.xml']);

        $main = $this->host->files[self::LS.'/httpd_config.xml'];
        $this->assertStringContainsString('<name>proxy-nginx-proxy</name>', $main);
        $this->assertStringContainsString('<address>'.TestNetwork::LOOPBACK.':8099</address>', $main);
        $this->assertStringContainsString('<useIpInProxyHeader>0</useIpInProxyHeader>', $main, 'the edge believes no forwarded address');
        $this->assertStringNotContainsString(TestNetwork::LOOPBACK.'T', $main);
    }

    // ---------------------------------------------------------------- the internal nginx-proxy

    public function test_the_internal_nginx_proxy_listens_on_loopback_only_and_keeps_every_other_port(): void
    {
        $this->currentWebserver('nginx-proxy');
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'https_ports' => json_encode([8443]),
        ]);
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key'], ['https_ports' => [8443]]);

        (new NginxProxy($this->host))->internal()->rebuildConfig([$domain]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8099 default_server;', $main);
        $this->assertStringNotContainsString(':80 default_server', $main);
        $this->assertStringNotContainsString(':443 ssl default_server', $main);
        $this->assertStringContainsString('real_ip_header X-Forwarded-For;', $main);
        $this->assertStringContainsString('map "$http_x_forwarded_port|$pa_visitor_scheme" $pa_visitor_port {', $main);
        $this->assertStringContainsString('"|https" 443;', $main);
        // A redirect to a relative path is not made absolute with this hop's own port (8099).
        $this->assertStringContainsString('absolute_redirect off;', $main);
        // :8443 and its siblings stay bound here, with TLS, because the edge server does not take them.
        $this->assertStringContainsString('listen '.TestNetwork::DOCUMENTATION_2.':8443 ssl default_server;', $main);
        $this->assertStringContainsString('ssl_certificate', $main);
        // Raw TCP/UDP is still nginx-proxy's.
        $this->assertStringContainsString('stream {', $main);
        $this->assertStringContainsString('include /opt/panelalpha/shared-hosting/webserver-config/nginx-proxy/stream[.]conf;', $main);
    }

    public function test_the_internal_nginx_proxy_keeps_the_admin_area_on_its_own_port(): void
    {
        // Behind an edge server the main config leaves :8443 to the app-lite vhost, so that vhost has to stay.
        $this->currentWebserver('nginx-proxy');
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_AA_PORT' => 8443, 'env.APP_LITE_CA_PORT' => null]);
        $this->appLiteTemplate();
        $this->host->files[self::PROXY.'/vhosts/app-lite.conf'] = 'left from the front';

        (new NginxProxy($this->host))->internal()->rebuildConfig([]);

        $appLite = $this->host->files[self::PROXY.'/vhosts/app-lite.conf'];
        $this->assertStringContainsString('listen '.$this->address().':8443 ssl default_server;', $appLite);
        $this->assertStringContainsString('error_page 497 https://$host:8443$request_uri;', $appLite);
        $this->assertStringContainsString('proxy_pass http://upstream-panel.app-lite.palocal-81;', $appLite);
        // The client area on 80/443 is the edge's: nothing here may bind those.
        $this->assertDoesNotMatchRegularExpression('/listen \S*:(80|443)( ssl)?;/', $appLite);
        $this->assertStringNotContainsString('upstream-panel.app-lite.palocal-80', $appLite);
        // One default server on :8443, the Admin Area's, not a second 404 one in the main config.
        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $this->assertDoesNotMatchRegularExpression('/^\s*listen \S*:?8443\b/m', $main);
        $this->assertStringContainsString('webserver-logs/nginx-proxy/app-lite', $this->host->snapshot());
    }

    public function test_the_internal_nginx_proxy_writes_no_app_lite_vhost_when_every_area_is_on_80_and_443(): void
    {
        $this->currentWebserver('nginx-proxy');
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_AA_PORT' => 443, 'env.APP_LITE_CA_PORT' => null, 'env.APP_LITE_CA_DOMAIN' => 'client.test']);
        $this->appLiteTemplate();
        $this->host->files[self::PROXY.'/vhosts/app-lite.conf'] = 'left from the front';

        (new NginxProxy($this->host))->internal()->rebuildConfig([]);

        $this->assertArrayNotHasKey(self::PROXY.'/vhosts/app-lite.conf', $this->host->files);
    }

    public function test_the_front_nginx_proxy_keeps_both_app_lite_areas(): void
    {
        $this->currentWebserver('nginx-proxy');
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_AA_PORT' => 8443, 'env.APP_LITE_CA_PORT' => null, 'env.APP_LITE_CA_DOMAIN' => 'client.test']);
        $this->appLiteTemplate();

        (new NginxProxy($this->host))->rebuildConfig([]);

        $appLite = $this->host->files[self::PROXY.'/vhosts/app-lite.conf'];
        $this->assertStringContainsString('listen '.$this->address().':8443 ssl default_server;', $appLite);
        $this->assertStringContainsString('listen '.$this->address().':443 ssl;', $appLite);
        $this->assertStringContainsString('server_name client.test;', $appLite);
    }

    public function test_a_community_panel_without_an_admin_area_port_rebuilds_both_fronts(): void
    {
        // A Community panel has no Admin Area, so APP_LITE_AA_PORT is empty and Config::getIntValue() is null.
        $this->currentWebserver('nginx-proxy');
        config(['env.APP_LITE_PROXY_ENABLED' => true, 'env.APP_LITE_AA_PORT' => '', 'env.APP_LITE_CA_PORT' => null, 'env.APP_LITE_CA_DOMAIN' => 'client.test']);
        $this->appLiteTemplate();

        (new NginxProxy($this->host))->rebuildConfig([]);

        $appLite = $this->host->files[self::PROXY.'/vhosts/app-lite.conf'];
        $this->assertStringContainsString('listen '.$this->address().':443 ssl;', $appLite);
        $this->assertDoesNotMatchRegularExpression('/^\s*listen \S*:?8443\b/m', $appLite);
        $this->assertDoesNotMatchRegularExpression('/^\s*listen \S*:?8443\b/m', $this->host->files[self::PROXY.'/nginx.conf']);

        // Behind an edge the client area is the edge's and there is no Admin Area port, so no app-lite vhost is left.
        (new NginxProxy($this->host))->internal()->rebuildConfig([]);

        $this->assertArrayNotHasKey(self::PROXY.'/vhosts/app-lite.conf', $this->host->files);
        $this->assertDoesNotMatchRegularExpression('/^\s*listen \S*:?8443\b/m', $this->host->files[self::PROXY.'/nginx.conf']);
    }

    public function test_an_internal_docker_vhost_is_plain_loopback_and_passes_the_visitors_scheme_on(): void
    {
        $this->currentWebserver('nginx-proxy');
        $domain = $this->dockerDomain('shop', 'shop.test', ['pem', 'key']);

        (new NginxProxy($this->host))->internal()->rebuildConfig([$domain]);

        $vhost = $this->host->files[self::PROXY.'/vhosts/shop.test.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8099;', $vhost);
        $this->assertStringNotContainsString('listen 80;', $vhost);
        $this->assertStringNotContainsString('ssl_certificate', $vhost);
        $this->assertStringNotContainsString('http2 on;', $vhost);
        $this->assertStringContainsString('set_real_ip_from '.TestNetwork::LOOPBACK.';', $vhost);
        $this->assertStringContainsString('real_ip_recursive on;', $vhost);
        // The app sees https and the visitor's port because the edge said so, not this hop's http and 8099; an edge
        // that sends no X-Forwarded-Port ((Open)LiteSpeed) gets the scheme's port from the main config's map.
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Proto $pa_visitor_scheme;', $vhost);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Port $pa_visitor_port;', $vhost);
        $this->assertStringNotContainsString('X-Forwarded-Port $server_port', $vhost);
        $this->assertStringNotContainsString('X-Forwarded-Proto $scheme', $vhost, 'the SSO locations too');
        $this->assertStringContainsString('proxy_set_header Host $host;', $vhost);
        // Suspension, site passwords and ModSecurity stay here, where they already were.
        $this->assertStringContainsString('location /shop-error-pages/', $vhost);
    }

    public function test_a_redirecting_app_over_plain_http_gets_no_internal_port_in_its_location(): void
    {
        // An app behind the internal proxy answers a plain-HTTP visitor with Location: http://chat.test/onboarding.
        // proxy_redirect makes that /onboarding, and nginx, left to itself, would send it back absolute with its own
        // listener: http://chat.test:8099/onboarding, which the visitor cannot reach.
        $this->currentWebserver('nginx-proxy');
        $domain = $this->dockerDomain('chat', 'chat.test', []);

        (new NginxProxy($this->host))->internal()->rebuildConfig([$domain]);

        $vhost = $this->host->files[self::PROXY.'/vhosts/chat.test.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::LOOPBACK.':8099;', $vhost);
        $this->assertStringContainsString('proxy_redirect http://$host/ /;', $vhost);
        $this->assertStringContainsString('proxy_redirect http://$host:8090/ /;', $vhost);
        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $this->assertMatchesRegularExpression('/^\s*absolute_redirect off;$/m', $main);
        $this->assertStringNotContainsString('port_in_redirect on', $main.$vhost);
        $this->assertStringNotContainsString('absolute_redirect on', $main.$vhost);
    }

    public function test_a_standalone_nginx_proxy_keeps_absolute_redirects(): void
    {
        // On :80/:443 itself nginx names no port in a redirect, so nothing there changes.
        $this->currentWebserver('nginx-proxy');
        $domain = $this->dockerDomain('chat', 'chat.test', []);

        (new NginxProxy($this->host))->rebuildConfig([$domain]);

        $this->assertStringNotContainsString('absolute_redirect', $this->host->files[self::PROXY.'/nginx.conf']);
    }

    public function test_an_internal_rebuild_keeps_no_php_site_vhost(): void
    {
        $this->currentWebserver('nginx-proxy');
        $php = $this->phpDomain('alice', 'alice.test', ['pem', 'key']);

        (new NginxProxy($this->host))->internal()->rebuildConfig([$php]);

        $this->assertArrayNotHasKey(self::PROXY.'/vhosts/alice.test.conf', $this->host->files);
    }

    public function test_the_internal_proxy_reloads_and_restarts_as_sites_proxy(): void
    {
        $this->currentWebserver('nginx-proxy');
        $proxy = (new NginxProxy($this->host))->internal();

        $proxy->reload();
        $proxy->restart();

        $this->assertSame('sites-proxy', $proxy->serviceName());
        $actions = array_column($this->requests(), 0);
        $this->assertContains('compose.proxyNginxReload', $actions);
        $this->assertNotContains('compose.nginxReload', $actions);
    }

    public function test_the_front_nginx_proxy_still_listens_on_every_address(): void
    {
        $this->currentWebserver('nginx-proxy');

        (new NginxProxy($this->host))->rebuildConfig([]);

        $main = $this->host->files[self::PROXY.'/nginx.conf'];
        $this->assertStringContainsString('listen '.TestNetwork::DOCUMENTATION_2.':80 default_server;', $main);
        $this->assertStringContainsString('listen '.TestNetwork::DOCUMENTATION_2.':443 ssl default_server;', $main);
        $this->assertStringNotContainsString(':8099', $main);
    }

    // ---------------------------------------------------------------- helpers

    private function projectDir(string $username): string
    {
        return $this->host->projectDirPath($username);
    }

    private function appLiteTemplate(): void
    {
        $name = 'virtualHost-nginx-proxy-app-lite';
        $this->host->files["/opt/engine/templates/{$name}.blade.php"] = (string) file_get_contents(dirname(base_path())."/templates/{$name}.blade.php");
    }

    private function address(): string
    {
        return TestNetwork::DOCUMENTATION_2;
    }

    private function currentWebserver(?string $slug): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $slug);
    }

    /**
     * @param  list<string>  $certs
     * @param  array<string, mixed>  $details
     */
    private function dockerDomain(string $username, string $name, array $certs, array $details = []): Domain
    {
        $user = $this->makeUser($username, ['template' => 'dind'], $name);
        $domain = $this->makeMainDomain($user, $name);
        $domain->setDetails(['document_root' => '', ...$details]);
        $domain->save();
        $this->writeCertificates($username, $name, $certs);
        $this->dockerRule($user, $name);

        return $domain;
    }

    /**
     * @param  list<string>  $certs
     * @param  array<string, mixed>  $details
     */
    private function phpDomain(string $username, string $name, array $certs, array $details = []): Domain
    {
        $user = $this->makeUser($username, [], $name);
        $domain = $this->makeMainDomain($user, $name);
        $domain->setDetails(['document_root' => "/{$name}/public_html", 'php_version' => '8.2', ...$details]);
        $domain->save();
        $this->writeCertificates($username, $name, $certs);

        return $domain;
    }

    /** @param  list<string>  $certs */
    private function writeCertificates(string $username, string $name, array $certs): void
    {
        $dir = $this->host->projectDirPath($username).'/ssl-certs';
        foreach ($certs as $extension) {
            $this->host->files["{$dir}/{$name}.{$extension}"] = $extension;
        }
    }

    private function dockerRule(User $user, string $name): void
    {
        $rule = new ProxyRule;
        $rule->fill([
            'user_id' => $user->id,
            'transport' => 'http',
            'server_name' => $name,
            'listen_port' => 443,
            'listen_ip' => '*',
            'upstream_host' => $user->username,
            'upstream_port' => 8090,
            'upstream_protocol' => 'http',
            'enabled' => true,
            'is_generated' => true,
        ]);
        $rule->save();
    }

    /** @return list<array{?string, list<string>}> */
    private function requests(): array
    {
        $requests = [];
        foreach ($this->host->journal as $entry) {
            if (preg_match('/^(?:exec|run) (\[.*\])$/', $entry, $m) !== 1) {
                continue;
            }
            $argv = json_decode($m[1], true);
            $requests[] = [LocalRoot::action($argv), LocalRoot::values($argv)];
        }

        return $requests;
    }
}
