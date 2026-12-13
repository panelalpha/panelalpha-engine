<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\System\Project\PhpHosting\WordPress\WpCli;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * With WP_DEBUG_LOG on, WP-CLI points PHP's error log at the site's debug.log, and the bundled phar is older than
 * PHP 8.4: every panel action that ran WP-CLI wrote its deprecation notices (`Mustache_Engine::loadSource(): Implicitly
 * marking parameter $cache as nullable`, `Creation of dynamic property`) there, and the WordPress Logs view showed
 * nothing else. The engine's `--exec` drops those notices and keeps every other one.
 */
class WpCliOwnDeprecationsTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-wpcli-deprecations-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_deprecations_in_the_phar_stay_out_of_the_log_and_the_sites_own_are_kept(): void
    {
        $phar = $this->dir.'/wp-cli.phar';
        $this->buildPhar($phar);
        $log = $this->dir.'/debug.log';

        // As WP-CLI does: the --exec code runs before WordPress loads, then wp_debug_mode() points the log at debug.log.
        $script = WpCli::ownDeprecationsDropped($phar)."\n"
            ."ini_set('log_errors', '1'); ini_set('error_log', ".var_export($log, true)."); ini_set('display_errors', '0'); error_reporting(E_ALL);\n"
            ."require 'phar://".$phar."/mustache.php';\n"
            ."require 'phar://".$phar."/command.php';\n"
            ."command();\n"
            ."trigger_error('a plugin deprecation', E_USER_DEPRECATED);\n"
            ."trigger_error('a plugin warning', E_USER_WARNING);\n";
        $run = new Process([PHP_BINARY, '-d', 'error_log=', '-r', $script]);
        $run->mustRun();

        $logged = (string) @file_get_contents($log);
        $this->assertStringNotContainsString('Implicitly marking parameter', $logged);
        $this->assertStringNotContainsString('Creation of dynamic property', $logged);
        $this->assertStringContainsString('a plugin deprecation', $logged);
        $this->assertStringContainsString('a plugin warning', $logged);
    }

    public function test_the_code_names_the_phar_it_runs_from(): void
    {
        $code = WpCli::ownDeprecationsDropped("/opt/it's.phar");

        $this->assertStringContainsString("'phar:///opt/it\\'s.phar/'", $code);
        $this->assertStringContainsString('E_DEPRECATED | E_USER_DEPRECATED', $code);
    }

    /** A phar with what PHP 8.4 deprecates in WP-CLI 2.8: an implicitly nullable parameter and a dynamic property. */
    private function buildPhar(string $path): void
    {
        $build = '$p = new Phar('.var_export($path, true).');'
            .'$p["mustache.php"] = "<?php class Mustache_Engine_Like { public function loadSource(string \$s, array \$cache = null) {} }";'
            .'$p["command.php"] = "<?php class User_Command_Like {} function command() { \$c = new User_Command_Like; \$c->fetcher = 1; }";'
            .'$p->setStub("<?php __HALT_COMPILER();");';
        (new Process([PHP_BINARY, '-d', 'phar.readonly=0', '-r', $build]))->mustRun();
    }
}
