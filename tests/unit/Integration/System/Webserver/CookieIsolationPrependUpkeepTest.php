<?php

namespace Tests\Integration\System\Webserver;

use App\Models\Setting;
use App\Models\User;
use App\System\Services\Webserver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * PHP fails every request while its vhost names a prepend that is missing or that open_basedir keeps it from opening,
 * so the prepend is written again after a home changed hands, and the vhost follows the project's open_basedir.
 */
class CookieIsolationPrependUpkeepTest extends TestCase
{
    use InMemoryDatabase;

    private const string DOMAIN = 'shop-4f2a.panelalpha.online';

    private const string ROOT = '/home/shop/shop-4f2a.panelalpha.online/public_html';

    private const string PREPEND = '/home/shop/.panelalpha-cookie-isolation.php';

    private string $engineDir;

    private WebserverHostDouble $host;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config([
            'env.APP_LITE_PROXY_ENABLED' => false,
            'env.APP_LITE_CA_PORT' => null,
            'env.APP_LITE_AA_PORT' => null,
            'env.APP_LITE_CA_DOMAIN' => null,
            'env.APP_LITE_AA_DOMAIN' => null,
        ]);
        $this->engineDir = sys_get_temp_dir().'/pa-prepend-upkeep-'.bin2hex(random_bytes(6));
        mkdir($this->engineDir.'/users/shop/php/8.3', 0777, true);
        putenv('PA_ROOT_LOCAL_ROOTS='.json_encode(['engine' => $this->engineDir]));
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates', $this->engineDir);
        $this->shop = $this->makeUser('shop', ['UID' => 1001, 'GID' => 1001], self::DOMAIN);
        $domain = $this->makeMainDomain($this->shop, self::DOMAIN);
        $domain->setDetails(['document_root' => '/'.self::DOMAIN.'/public_html', 'php_version' => '8.3']);
        $domain->save();
        $this->shop->unsetRelation('domains');
        $this->host->files[$this->engineDir.'/webserver-config/openlitespeed/httpd_config.conf'] = "serverName engine\n";
        $this->host->files[$this->engineDir.'/webserver-config/litespeed/httpd_config.xml'] =
            "<httpServerConfig>\n  <listenerList>\n  </listenerList>\n  <virtualHostList>\n  </virtualHostList>\n</httpServerConfig>\n";
    }

    protected function tearDown(): void
    {
        $this->serveWith(null);
        putenv('PA_ROOT_LOCAL_ROOTS');
        exec('rm -rf '.escapeshellarg($this->engineDir));
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function liteSpeedServers(): iterable
    {
        yield 'LiteSpeed' => ['litespeed'];
        yield 'OpenLiteSpeed' => ['openlitespeed'];
    }

    #[DataProvider('liteSpeedServers')]
    public function test_a_home_without_the_prepend_gets_it_back_as_roots_own(string $webserver): void
    {
        $this->serveWith($webserver);

        $this->host->webserver()->keepCookieIsolationPrepend($this->shop);

        $this->assertStringContainsString("0 => 'panelalpha.online'", $this->host->files[self::PREPEND]);
        $this->assertContains('replace '.self::PREPEND.' -', $this->journalHeads());
    }

    public function test_nothing_is_done_where_no_vhost_names_a_prepend(): void
    {
        $bob = $this->makeUser('bob', [], 'bob.test');
        $this->makeMainDomain($bob, 'bob.test');
        $container = $this->makeUser('box', ['template' => 'dind'], 'box.panelalpha.online');
        $this->makeMainDomain($container, 'box.panelalpha.online');

        foreach ([['nginx-proxy', $this->shop], ['apache', $this->shop], ['nginx', $this->shop], ['openlitespeed', $bob], ['openlitespeed', $container]] as [$webserver, $user]) {
            $this->serveWith($webserver);
            $this->host->webserver()->keepCookieIsolationPrepend($user);
            $this->host->webserver()->followOpenBasedir($user);
        }

        $this->assertSame([], $this->host->journal);
    }

    #[DataProvider('liteSpeedServers')]
    public function test_the_vhost_drops_the_prepend_while_the_domains_open_basedir_excludes_it(string $webserver): void
    {
        $this->serveWith($webserver);

        $this->assertPrependNamedWith([self::ROOT.'/.user.ini' => 'open_basedir='.self::ROOT.":/tmp\n"], false, $webserver);
        $this->assertPrependNamedWith([self::ROOT.'/.user.ini' => "open_basedir=/home/shop/:/tmp\n"], true, $webserver);
        $this->assertPrependNamedWith([self::ROOT.'/.user.ini' => null], true, $webserver);
    }

    public function test_the_vhost_follows_the_php_versions_open_basedir(): void
    {
        $this->serveWith('openlitespeed');
        $ini = $this->engineDir.'/users/shop/php/8.3/custom.ini';

        file_put_contents($ini, 'open_basedir='.self::ROOT.":/tmp\n");
        $this->assertPrependNamedWith([], false, 'openlitespeed');

        file_put_contents($ini, '');
        $this->assertPrependNamedWith([], true, 'openlitespeed');
    }

    public function test_the_vhost_drops_the_prepend_while_a_htaccess_open_basedir_excludes_it(): void
    {
        $this->serveWith('openlitespeed');

        $this->assertPrependNamedWith([self::ROOT.'/.htaccess' => 'php_value open_basedir "'.self::ROOT."/:/tmp\"\n"], false, 'openlitespeed');
        $this->assertPrependNamedWith([self::ROOT.'/.htaccess' => "RewriteEngine On\n"], true, 'openlitespeed');
    }

    /** @param  array<string, ?string>  $files  what the home holds by then; null for a file that is gone */
    private function assertPrependNamedWith(array $files, bool $named, string $webserver): void
    {
        foreach ($files as $path => $contents) {
            if ($contents === null) {
                unset($this->host->files[$path]);
            } else {
                $this->host->files[$path] = $contents;
            }
        }
        $this->host->journal = [];

        $this->host->webserver()->followOpenBasedir($this->shop);

        $vhost = $this->engineDir."/webserver-config/{$webserver}/vhosts/".self::DOMAIN.($webserver === 'litespeed' ? '.xml' : '.conf');
        $this->assertSame($named, str_contains($this->host->files[$vhost], 'auto_prepend_file '.self::PREPEND), json_encode($files) ?: '');
        $this->assertStringContainsString('compose.litespeedControl', $this->host->snapshot(), 'the webserver reads the new vhost');
    }

    /** @return list<string> */
    private function journalHeads(): array
    {
        return array_map(static fn (string $entry): string => (string) strtok($entry, "\n"), $this->host->journal);
    }

    private function serveWith(?string $webserver): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $webserver);
        (new \ReflectionProperty(Webserver::class, 'currentPhpServer'))->setValue(null, null);
    }
}
