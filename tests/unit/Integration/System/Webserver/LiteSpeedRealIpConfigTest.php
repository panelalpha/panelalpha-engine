<?php

namespace Tests\Integration\System\Webserver;

use App\System\Services\Webserver\Litespeed;
use App\System\Services\Webserver\Openlitespeed;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Which peer (Open)LiteSpeed believes about the visitor's address. Left out, both believe X-Forwarded-For from any of
 * their own addresses, so a request made on the server itself could name any visitor as PHP's REMOTE_ADDR, and the
 * server-level accessControl that marks a trusted peer is the FIRST one in the file. A setting named `useIpInProxy`
 * was written before; neither server reads that key.
 */
class LiteSpeedRealIpConfigTest extends TestCase
{
    /** The top of the stock OpenLiteSpeed httpd_config.conf, as the image ships it (tabs and all). */
    private const OLS_STOCK = "serverName\nuser                                    nobody\n\naccessControl{\n\tallow                                   ALL\n\tdeny\n}\n\nmodule cache {\n  ls_enabled 1\n}\n";

    private const LS_STOCK = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<httpServerConfig>\n    <serverName>\$HOSTNAME</serverName>\n"
        ."   <security>\n        <accessDenyDir>\n            <dir>/</dir>\n        </accessDenyDir>\n        <accessControl>\n"
        ."            <allow>ALL</allow>\n            <deny></deny>\n        </accessControl>\n    </security>\n</httpServerConfig>\n";

    /** An earlier engine left this, with the unread key and a second accessControl the server never reads. */
    private const OLS_OLD_FRONT_BLOCK = "\n# panelalpha-cloudflare-realip-begin\nserver {\n  useIpInProxy 2\n}\naccessControl {\n  allow ALL, "
        .TestNetwork::LOOPBACK."T\n}\n# panelalpha-cloudflare-realip-end\n";

    public function test_an_openlitespeed_edge_believes_no_forwarded_header_and_drops_what_the_front_left(): void
    {
        $config = Openlitespeed::openlitespeedRealIpConfig(self::OLS_STOCK.self::OLS_OLD_FRONT_BLOCK, false);

        $this->assertStringContainsString("# panelalpha-cloudflare-realip-begin\nuseIpInProxyHeader 0\n# panelalpha-cloudflare-realip-end\n", $config);
        $this->assertStringNotContainsString('useIpInProxy ', $config);
        $this->assertStringNotContainsString(TestNetwork::LOOPBACK, $config, 'nothing is a trusted proxy at the edge');
        $this->assertSame(1, substr_count($config, 'accessControl'), 'one accessControl, the stock one, still allowing everyone');
        $this->assertStringContainsString("accessControl{\n\tallow                                   ALL\n\tdeny\n}", $config);
    }

    public function test_behind_the_front_openlitespeed_trusts_the_loopback_in_its_first_access_control(): void
    {
        $config = Openlitespeed::openlitespeedRealIpConfig(self::OLS_STOCK, true);

        $this->assertStringContainsString("accessControl{\n\tallow                                   ALL, ".TestNetwork::LOOPBACK."T\n\tdeny\n}", $config);
        $this->assertStringContainsString("useIpInProxyHeader 2\n", $config);
        $this->assertSame(1, substr_count($config, 'accessControl'));
    }

    public function test_switching_openlitespeed_back_and_forth_settles_on_the_same_file(): void
    {
        $edge = Openlitespeed::openlitespeedRealIpConfig(self::OLS_STOCK, false);
        $front = Openlitespeed::openlitespeedRealIpConfig($edge, true);

        $this->assertSame($front, Openlitespeed::openlitespeedRealIpConfig($front, true));
        $this->assertSame($edge, Openlitespeed::openlitespeedRealIpConfig($front, false));
    }

    public function test_an_openlitespeed_config_without_an_access_control_gets_one_in_the_block(): void
    {
        $config = Openlitespeed::openlitespeedRealIpConfig("serverName engine\n", true);

        $this->assertStringEndsWith("useIpInProxyHeader 2\naccessControl {\n  allow ALL, ".TestNetwork::LOOPBACK."T\n}\n# panelalpha-cloudflare-realip-end\n", $config);
    }

    public function test_a_litespeed_edge_believes_no_forwarded_header_and_keeps_its_access_control(): void
    {
        $old = str_replace('<serverName>', "<!-- panelalpha-cloudflare-realip-begin -->\n<useIpInProxy>2</useIpInProxy>\n<accessControl>\n  <allow>ALL</allow>\n  <allow>"
            .TestNetwork::LOOPBACK."T</allow>\n</accessControl>\n<!-- panelalpha-cloudflare-realip-end -->\n<serverName>", self::LS_STOCK);

        $config = Litespeed::litespeedRealIpConfig($old, false);

        $this->assertStringContainsString("<httpServerConfig>\n    <!-- panelalpha-cloudflare-realip-begin -->\n<useIpInProxyHeader>0</useIpInProxyHeader>\n", $config);
        $this->assertStringNotContainsString('<useIpInProxy>', $config);
        $this->assertStringNotContainsString(TestNetwork::LOOPBACK, $config);
        $this->assertSame(1, substr_count($config, '<accessControl>'));
        $this->assertStringContainsString("<accessControl>\n            <allow>ALL</allow>\n            <deny></deny>", $config);
    }

    public function test_behind_the_front_litespeed_marks_the_loopback_trusted_in_its_security_section(): void
    {
        $config = Litespeed::litespeedRealIpConfig(self::LS_STOCK, true);

        $this->assertStringContainsString('<useIpInProxyHeader>2</useIpInProxyHeader>', $config);
        $this->assertStringContainsString('<allow>ALL, '.TestNetwork::LOOPBACK.'T</allow>', $config);
        $this->assertSame($config, Litespeed::litespeedRealIpConfig($config, true));
        $this->assertSame(Litespeed::litespeedRealIpConfig(self::LS_STOCK, false), Litespeed::litespeedRealIpConfig($config, false));
    }

    public function test_a_litespeed_config_without_an_access_control_gets_one_where_litespeed_reads_it(): void
    {
        $withSecurity = Litespeed::litespeedRealIpConfig("<httpServerConfig>\n  <security>\n    <accessDenyDir>/</accessDenyDir>\n  </security>\n</httpServerConfig>\n", true);
        $withoutSecurity = Litespeed::litespeedRealIpConfig("<httpServerConfig>\n  <serverName>engine</serverName>\n</httpServerConfig>\n", true);

        $trusted = '<allow>ALL, '.TestNetwork::LOOPBACK.'T</allow>';
        $this->assertMatchesRegularExpression('#<security>.*<accessControl>\s*'.preg_quote($trusted, '#').'\s*</accessControl>\s*</security>#s', $withSecurity);
        $this->assertMatchesRegularExpression('#<security>\s*<accessControl>\s*'.preg_quote($trusted, '#').'\s*</accessControl>\s*</security>\s*</httpServerConfig>#s', $withoutSecurity);
    }
}
