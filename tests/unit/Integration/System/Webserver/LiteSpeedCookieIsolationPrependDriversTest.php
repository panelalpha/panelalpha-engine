<?php

namespace Tests\Integration\System\Webserver;

use App\Models\Setting;
use App\System\Services\Webserver\LiteSpeedPhpCookieIsolation;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Openlitespeed;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A rebuild of either LiteSpeed server writes the prepend of an account named under a shared zone into its root-owned
 * home and names it in that account's vhost; an account with custom domains only gets neither.
 */
class LiteSpeedCookieIsolationPrependDriversTest extends TestCase
{
    use InMemoryDatabase;

    private const string SHARED = 'shop-4f2a.panelalpha.online';

    private const string PREPEND = '/home/shop/.panelalpha-cookie-isolation.php';

    private WebserverHostDouble $host;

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
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $this->makeMainDomain($this->makeUser('shop', [], self::SHARED), self::SHARED);
        $this->makeMainDomain($this->makeUser('bob', [], 'bob.test'), 'bob.test');
        $this->host->files['/opt/engine/webserver-config/litespeed/httpd_config.xml'] = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<httpServerConfig>
  <serverName>engine</serverName>
  <listenerList>
  </listenerList>
  <virtualHostList>
  </virtualHostList>
</httpServerConfig>

XML;
        $this->host->files['/opt/engine/webserver-config/openlitespeed/httpd_config.conf'] = "serverName engine\n";
        putenv('PA_ROOT_LOCAL_ROOTS={"engine":"/opt/engine"}');
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_litespeed_rebuild_writes_the_prepend_and_names_it_for_the_shared_account_only(): void
    {
        (new Litespeed($this->host))->rebuildConfig();

        $this->assertPrependWritten();
        $vhosts = '/opt/engine/webserver-config/litespeed/vhosts/';
        $this->assertStringContainsString('php_admin_value auto_prepend_file '.self::PREPEND, $this->host->files[$vhosts.self::SHARED.'.xml']);
        $this->assertStringNotContainsString('phpIniOverride', $this->host->files[$vhosts.'bob.test.xml']);
    }

    public function test_an_openlitespeed_rebuild_writes_the_prepend_and_names_it_for_the_shared_account_only(): void
    {
        (new Openlitespeed($this->host))->rebuildConfig();

        $this->assertPrependWritten();
        $vhosts = '/opt/engine/webserver-config/openlitespeed/vhosts/';
        $this->assertStringContainsString('php_admin_value auto_prepend_file '.self::PREPEND, $this->host->files[$vhosts.self::SHARED.'.conf']);
        $this->assertStringNotContainsString('phpIniOverride', $this->host->files[$vhosts.'bob.test.conf']);
    }

    private function assertPrependWritten(): void
    {
        $this->assertArrayHasKey(self::PREPEND, $this->host->files);
        $this->assertStringContainsString("0 => 'panelalpha.online'", $this->host->files[self::PREPEND]);
        $this->assertStringStartsWith(rtrim((string) file_get_contents(LiteSpeedPhpCookieIsolation::libraryPath())), $this->host->files[self::PREPEND]);
        $this->assertArrayNotHasKey('/home/bob/.panelalpha-cookie-isolation.php', $this->host->files);
        $this->assertContains('replace '.self::PREPEND.' -', array_map(static fn (string $line): string => strtok($line, "\n"), $this->host->journal));
    }
}
