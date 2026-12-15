<?php

namespace Tests\Integration\System\Webserver;

use App\Models\Domain;
use App\Models\Setting;
use App\System\Services\Webserver;
use App\System\Services\Webserver\NginxProxy;
use App\System\Services\Webserver\PhpServer;
use ReflectionProperty;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * `webserver.sh --set apache` points the host-state file docker-compose.yml-php-server at a variant with an absolute
 * symlink. The broker's file actions refuse symlinks, so a front render that read it through them saw no PHP server
 * and sent PHP sites to the account container (502). The front, the facade and the details all resolve it the same
 * way, in core, from the link itself.
 */
class PhpServerLinkTest extends TestCase
{
    use InMemoryDatabase;

    private string $engineDir;

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
        $this->engineDir = sys_get_temp_dir().'/php-server-link-'.bin2hex(random_bytes(4));
        mkdir($this->engineDir);
        foreach (PhpServer::choices() as $server) {
            $labels = $server === PhpServer::ACCOUNT ? '' : "    labels:\n      - com.panelalpha.php-server={$server}\n";
            file_put_contents("{$this->engineDir}/docker-compose.yml-php-server-{$server}", $labels === '' ? "services: {}\n" : "services:\n  sites-backend:\n{$labels}");
        }
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates', $this->engineDir);
        $this->facadeState('nginx-proxy', null);
    }

    protected function tearDown(): void
    {
        $this->facadeState(null, null);
        foreach (glob("{$this->engineDir}/*") ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->engineDir);
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_php_server_symlink_the_broker_refuses_still_routes_php_sites_to_it(): void
    {
        $link = $this->linkTo('apache');
        $this->assertFalse($this->host->filesystem()->fileExists($link), 'the broker side sees no such file');

        $vhost = $this->render($this->domain('alice', 'alice.test'));

        $this->assertSame(2, substr_count($vhost, 'proxy_pass http://'.TestNetwork::LOOPBACK.':8098;'));
        $this->assertStringNotContainsString('$userhost', $vhost);
    }

    public function test_every_reader_resolves_the_same_php_server(): void
    {
        $this->linkTo('nginx');
        $facade = new Webserver($this->host);

        $this->assertSame('nginx', $facade->phpServer());
        $this->assertSame('nginx', $facade->phpServingWebserver());
        $this->assertStringContainsString('proxy_pass http://'.TestNetwork::LOOPBACK.':8098;', $this->render($this->domain('alice', 'alice.test')));
    }

    public function test_the_account_link_or_none_keeps_php_sites_in_the_account_container(): void
    {
        $domain = $this->domain('alice', 'alice.test');
        $this->assertStringContainsString('proxy_pass http://$userhost:80;', $this->render($domain));

        $this->linkTo('account');
        $vhost = $this->render($domain);
        $this->assertStringContainsString('proxy_pass http://$userhost:80;', $vhost);
        $this->assertStringNotContainsString('8098', $vhost);
    }

    public function test_a_link_whose_target_this_process_cannot_see_still_names_its_variant(): void
    {
        symlink('/nonexistent/engine/docker-compose.yml-php-server-litespeed', "{$this->engineDir}/".PhpServer::COMPOSE_FILE);

        $this->assertSame('litespeed', PhpServer::fromEngineDir($this->engineDir));
    }

    /**
     * Whichever serves PHP behind it, nginx-proxy never hands out a site's logs, database dumps, backups or PHP settings
     * (WordPress's wp-content/debug.log holds stack traces and absolute paths). Checked on nginx 1.29: those answer
     * 404, and uploads, the site and the ACME challenge are still served.
     */
    public function test_a_php_site_never_serves_its_logs_dumps_backups_or_php_settings(): void
    {
        $domain = $this->domain('alice', 'alice.test');
        $deny = "location ~* (?:\\.(?:log|sql|bak|save|orig|swp|swo)|\\.sql\\.[^/]+|/wp-config\\.php[^/]+|[^/]~|/\\.user\\.ini|/\\.env(?:[._-][^/]*)?|/\\.(?:git|svn|hg)(?:/.*)?)\\.*$ {\n        return 404;\n    }";

        foreach (['account', 'nginx'] as $server) {
            $this->linkTo($server);
            $vhost = $this->render($domain);
            $this->assertSame(2, substr_count($vhost, 'location ~* (?:\\.(?:log|sql|bak|save|orig|swp|swo)|\\.sql\\.[^/]+|/wp-config\\.php[^/]+|[^/]~|/\\.user\\.ini|/\\.env(?:[._-][^/]*)?|/\\.(?:git|svn|hg)(?:/.*)?)\\.*$ {'), "{$server}: both listeners");
            $this->assertStringContainsString($deny, $vhost, $server);
            $this->assertLessThan(strpos($vhost, 'location / {'), strpos($vhost, $deny), "{$server}: before anything is proxied");
        }
    }

    private function linkTo(string $server): string
    {
        $link = "{$this->engineDir}/".PhpServer::COMPOSE_FILE;
        @unlink($link);
        symlink("{$this->engineDir}/docker-compose.yml-php-server-{$server}", $link);

        return $link;
    }

    private function render(Domain $domain): string
    {
        (new NginxProxy($this->host))->rebuildDomainConfig($domain);

        return $this->host->files["{$this->engineDir}/webserver-config/nginx-proxy/vhosts/{$domain->domain}.conf"];
    }

    private function domain(string $username, string $name): Domain
    {
        $domain = $this->makeMainDomain($this->makeUser($username, [], $name), $name);
        $domain->setDetails(['php_version' => '8.2']);
        $domain->save();
        $certs = $this->host->projectDirPath($username).'/ssl-certs';
        $this->host->files["{$certs}/{$name}.pem"] = 'pem';
        $this->host->files["{$certs}/{$name}.key"] = 'key';

        return $domain;
    }

    private function facadeState(?string $front, ?string $phpServer): void
    {
        (new ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $front);
        (new ReflectionProperty(Webserver::class, 'currentPhpServer'))->setValue(null, $phpServer);
    }
}
