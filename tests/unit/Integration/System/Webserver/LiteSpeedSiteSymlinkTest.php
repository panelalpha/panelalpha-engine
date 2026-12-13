<?php

namespace Tests\Integration\System\Webserver;

use App\Models\Setting;
use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Openlitespeed;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A link a tenant plants in its document root must not hand its site another account's files or the host's.
 *
 * OpenLiteSpeed before 1.9.5 checked `restrained` only for a link that is the requested file itself: a link to a
 * directory (`d -> /etc`, then `/d/passwd`) was served, whatever `allowSymbolLink` said. 1.9.5 checks every link on
 * the path. On top of that a site's vhost follows a link only when its owner also owns the target ("If Owner Match"),
 * so the vhost root is not the only thing standing between a tenant and the rest of `/home`.
 */
class LiteSpeedSiteSymlinkTest extends TestCase
{
    use InMemoryDatabase;

    private const OWNER_MATCH = '2';

    private const OLS_BASE_FIXED = '1.9.5';

    private WebserverHostDouble $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Setting::setRuntimeSettings([
            'default_ipv4' => TestNetwork::DOCUMENTATION_2,
            'default_ipv6' => '2001:db8::7',
        ]);
        config([
            'env.APP_LITE_PROXY_ENABLED' => false,
            'env.APP_LITE_CA_PORT' => null,
            'env.APP_LITE_AA_PORT' => null,
            'env.APP_LITE_CA_DOMAIN' => null,
            'env.APP_LITE_AA_DOMAIN' => null,
        ]);
        $this->host = new WebserverHostDouble(dirname(base_path()).'/templates');
        $alice = $this->makeUser('alice', [], 'alice.test');
        $this->makeMainDomain($alice, 'alice.test');
        $bob = $this->makeUser('bob', [], 'bob.test');
        $domain = $this->makeMainDomain($bob, 'bob.test');
        $domain->setDetails(['document_root' => '/bob.test/web']);
        $domain->save();
        // The main configs as the characterisation test seeds them.
        $this->host->files['/opt/engine/webserver-config/litespeed/httpd_config.xml'] = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<httpServerConfig>
  <serverName>engine</serverName>
  <listenerList>
    <listener><name>old</name></listener>
  </listenerList>
  <virtualHostList>
    <virtualHost><name>old</name></virtualHost>
  </virtualHostList>
</httpServerConfig>

XML;
        $this->host->files['/opt/engine/webserver-config/openlitespeed/httpd_config.conf'] = <<<'CONF'
serverName engine
user nobody

listener Default {
  address *:80
  secure 0
  map old old.test
}

virtualhost old {
  vhRoot /old
}

module cgi {
}
CONF;
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_an_openlitespeed_site_follows_a_link_only_when_its_owner_owns_the_target(): void
    {
        (new Openlitespeed($this->host))->rebuildConfig();

        $config = $this->host->files['/opt/engine/webserver-config/openlitespeed/httpd_config.conf'];
        preg_match_all('/^virtualhost (\S+) \{\n  vhRoot\s+\/home\/.*?\n\}/ms', $config, $sites);
        $this->assertSame(['alice.test', 'bob.test'], $sites[1]);
        foreach ($sites[0] as $i => $site) {
            $this->assertMatchesRegularExpression('/^  allowSymbolLink\s+'.self::OWNER_MATCH.'$/m', $site, $sites[1][$i]);
            $this->assertMatchesRegularExpression('/^  restrained\s+1$/m', $site, $sites[1][$i]);
        }
    }

    public function test_a_litespeed_site_follows_a_link_only_when_its_owner_owns_the_target(): void
    {
        (new Litespeed($this->host))->rebuildConfig();

        $config = $this->host->files['/opt/engine/webserver-config/litespeed/httpd_config.xml'];
        preg_match_all('#<virtualHost>\s*<name>([^<]+)</name>\s*<vhRoot>/home/.*?</virtualHost>#s', $config, $sites);
        $this->assertSame(['alice.test', 'bob.test'], $sites[1]);
        foreach ($sites[0] as $i => $site) {
            $this->assertStringContainsString('<allowSymbolLink>'.self::OWNER_MATCH.'</allowSymbolLink>', $site, $sites[1][$i]);
            $this->assertStringContainsString('<restrained>1</restrained>', $site, $sites[1][$i]);
        }
    }

    public function test_the_openlitespeed_image_is_built_on_a_release_that_checks_directory_links(): void
    {
        $dockerfile = (string) file_get_contents(dirname(base_path()).'/dockerfiles/Dockerfile-openlitespeed');

        $this->assertMatchesRegularExpression('/^FROM litespeedtech\/openlitespeed:(\d+\.\d+\.\d+(?:\.\d+)?)-/m', $dockerfile);
        preg_match('/^FROM litespeedtech\/openlitespeed:(\d+\.\d+\.\d+(?:\.\d+)?)-/m', $dockerfile, $base);
        $this->assertTrue(
            version_compare($base[1], self::OLS_BASE_FIXED, '>='),
            "OpenLiteSpeed {$base[1]} serves a file through a link to a directory outside the vhost root; ".self::OLS_BASE_FIXED.' is the first release that refuses it.'
        );
    }
}
