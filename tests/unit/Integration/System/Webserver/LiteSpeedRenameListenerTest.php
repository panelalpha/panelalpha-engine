<?php

namespace Tests\Integration\System\Webserver;

use App\Lib\Domains\MainDomainRename;
use App\Models\Domain;
use App\Models\Setting;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Openlitespeed;
use App\System\Services\Webserver\WebserverInterface;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A main domain rename puts the new name on the host before its row is saved, then deletes the old name, and only
 * then swaps the rows ({@see MainDomainRename}). (Open)LiteSpeed render every site from the saved
 * rows, so the old name's delete rendered a config in which the renamed site was on no listener; when it was the
 * only one, the config had no listener at all, and the server stopped ("No listener is available, stop server!")
 * for every site it serves.
 */
class LiteSpeedRenameListenerTest extends TestCase
{
    use InMemoryDatabase;

    private const LS_CONFIG = '/opt/engine/webserver-config/litespeed/httpd_config.xml';

    private const OLS_CONFIG = '/opt/engine/webserver-config/openlitespeed/httpd_config.conf';

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings(['default_ipv4' => TestNetwork::DOCUMENTATION_2]);
        config(['env.APP_LITE_PROXY_ENABLED' => false]);
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $this->host->files[self::LS_CONFIG] = "<?xml version=\"1.0\"?>\n<httpServerConfig>\n  <listenerList>\n    <listener><name>old</name></listener>\n  </listenerList>\n  <virtualHostList>\n  </virtualHostList>\n</httpServerConfig>\n";
        $this->host->files[self::OLS_CONFIG] = "serverName engine\n\nlistener Default {\n  address *:80\n  secure 0\n}\n";
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_openlitespeed_behind_the_front_keeps_its_listener_through_a_rename_of_its_only_site(): void
    {
        $ols = (new Openlitespeed($this->host))->placeBehindFront();
        $loopback = TestNetwork::LOOPBACK;

        $new = $this->renameStepByStep($ols, function () use ($loopback): void {
            $config = $this->host->files[self::OLS_CONFIG];
            $this->assertStringContainsString("listener {$loopback} {\n  address                 {$loopback}:8098\n", $config, 'the old name is gone and the server keeps a listener');
            $this->assertStringContainsString('map fallback *', $config);
        });

        $ols->rebuildDomainConfig($new);

        $config = $this->host->files[self::OLS_CONFIG];
        $this->assertSame(1, preg_match_all('/^listener /m', $config), 'one loopback listener');
        $this->assertStringContainsString('map new.test new.test', $config);
        $this->assertStringContainsString('virtualhost new.test {', $config);
        $this->assertStringNotContainsString('virtualhost old.test', $config);
        $this->assertStringNotContainsString('map old.test', $config);
    }

    public function test_litespeed_behind_the_front_keeps_its_listener_through_a_rename_of_its_only_site(): void
    {
        $ls = (new Litespeed($this->host))->placeBehindFront();
        $loopback = TestNetwork::LOOPBACK;

        $new = $this->renameStepByStep($ls, function () use ($loopback): void {
            $this->assertMatchesRegularExpression("#<listener>\\s*<name>{$loopback}</name>\\s*<address>{$loopback}:8098</address>#", $this->host->files[self::LS_CONFIG]);
        });

        $ls->rebuildDomainConfig($new);

        $this->assertMatchesRegularExpression('#<vhost>new\.test</vhost>\s*<domain>new\.test#', $this->host->files[self::LS_CONFIG]);
    }

    public function test_openlitespeed_as_the_front_keeps_a_listener_on_the_default_address_with_no_site(): void
    {
        $ols = new Openlitespeed($this->host);
        $address = TestNetwork::DOCUMENTATION_2;

        $this->renameStepByStep($ols, function () use ($address): void {
            $config = $this->host->files[self::OLS_CONFIG];
            $this->assertStringContainsString("listener {$address} {\n  address                 {$address}:80\n", $config);
            $this->assertStringContainsString("listener {$address}-SSL {\n  address                 {$address}:443\n", $config);
        });
    }

    public function test_litespeed_as_the_front_keeps_a_listener_on_the_default_address_with_no_site(): void
    {
        $address = TestNetwork::DOCUMENTATION_2;

        $this->renameStepByStep(new Litespeed($this->host), function () use ($address): void {
            $config = $this->host->files[self::LS_CONFIG];
            $this->assertStringContainsString("<address>{$address}:80</address>", $config);
            $this->assertStringContainsString("<address>{$address}:443</address>", $config);
        });
    }

    public function test_a_site_still_on_the_listener_gets_no_extra_listener(): void
    {
        $this->makeMainDomain($this->makeUser('bob', [], 'bob.test'), 'bob.test');
        $ols = (new Openlitespeed($this->host))->placeBehindFront();

        $this->renameStepByStep($ols, function (): void {
            $config = $this->host->files[self::OLS_CONFIG];
            $this->assertSame(1, preg_match_all('/^listener /m', $config));
            $this->assertStringContainsString('map bob.test bob.test', $config);
        });
    }

    /**
     * The webserver calls of a main domain rename of alice's PHP site from old.test to new.test, with $afterDelete
     * run on the config the old name's delete left; returns the saved new row.
     */
    private function renameStepByStep(WebserverInterface $driver, callable $afterDelete): Domain
    {
        $alice = $this->makeUser('alice', [], 'old.test');
        $old = $this->makeMainDomain($alice, 'old.test');
        $driver->rebuildConfig();

        $new = $old->replicate();
        $new->domain = 'new.test';
        $driver->addDomain($new);
        $driver->deleteDomainConfig('old.test');
        $afterDelete();

        $old->delete();
        $new->save();

        return $new;
    }
}
