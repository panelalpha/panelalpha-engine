<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\System\Project\PhpHosting\WordPress\MustUsePlugin;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A WP-CLI run of a project whose main domain is served over HTTPS is told the request came over HTTPS, as a visitor's
 * does: WordPress then builds https URLs, and the cron run a command spawns reaches wp-cron.php instead of the front's
 * 301, which left its lock set for a minute. A domain with SSL turned off, or a project without one, is told nothing.
 */
class WpCliHttpsContextTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_site_served_over_https_is_told_so(): void
    {
        $served = $this->makeUser('served', [], 'served.test');
        $this->makeMainDomain($served, 'served.test');

        $context = MustUsePlugin::webserverContext($served->fresh());

        $this->assertSame(MustUsePlugin::HTTPS_ON_LOAD.MustUsePlugin::WEBSERVER_CONTEXT_ON_LOAD, $context);
        $run = new Process([PHP_BINARY, '-r', 'class WP_CLI { public static function add_wp_hook() {} }'.$context.'echo $_SERVER["HTTPS"] ?? "-";']);
        $run->run();
        $this->assertSame('on', $run->getOutput(), $run->getErrorOutput());
    }

    public function test_a_site_with_ssl_off_or_no_domain_is_told_nothing(): void
    {
        $plain = $this->makeUser('plain', [], 'plain.test');
        $domain = $this->makeMainDomain($plain, 'plain.test');
        $domain->setDetails(['ssl_disabled' => true]);
        $domain->save();
        $bare = $this->makeUser('bare');

        $this->assertSame(MustUsePlugin::WEBSERVER_CONTEXT_ON_LOAD, MustUsePlugin::webserverContext($plain->fresh()));
        $this->assertSame(MustUsePlugin::WEBSERVER_CONTEXT_ON_LOAD, MustUsePlugin::webserverContext($bare));
        $this->assertSame(MustUsePlugin::WEBSERVER_CONTEXT_ON_LOAD, MustUsePlugin::webserverContext(null));
    }
}
