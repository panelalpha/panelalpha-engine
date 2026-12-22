<?php

namespace Tests\Integration\System\Webserver;

use App\Lib\Domains\NamingZones;
use App\System\Services\Webserver\CookieIsolation;
use App\System\Services\Webserver\CookieScope;
use App\System\Services\Webserver\LiteSpeedPhpCookieIsolation;
use Illuminate\Support\Facades\Blade;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Both LiteSpeed servers name the account's PHP prepend as an admin value, and the prepend carries the nginx rules. */
class LiteSpeedPhpCookieIsolationTest extends TestCase
{
    private const string NAME = 'shop-4f2a.panelalpha.online';

    private const string PREPEND = '/home/shop/.panelalpha-cookie-isolation.php';

    public function test_litespeed_names_the_prepend_as_an_admin_value(): void
    {
        $vhost = $this->render('virtualHostConfig-litespeed.blade.php', [...$this->enterpriseVars(), ...LiteSpeedPhpCookieIsolation::templateVars(self::PREPEND)]);

        $this->assertStringContainsString('<phpIniOverride>php_admin_value auto_prepend_file '.self::PREPEND.'</phpIniOverride>', $vhost);
    }

    public function test_openlitespeed_names_the_prepend_as_an_admin_value(): void
    {
        $vhost = $this->render('virtualHostConfig-openlitespeed.blade.php', [...$this->openlitespeedVars(), ...LiteSpeedPhpCookieIsolation::templateVars(self::PREPEND)]);

        $this->assertMatchesRegularExpression('/^phpIniOverride  \{\n  php_admin_value auto_prepend_file '.preg_quote(self::PREPEND, '/').'\n\}$/m', $vhost);
    }

    public function test_without_a_prepend_both_vhosts_render_unchanged(): void
    {
        $none = LiteSpeedPhpCookieIsolation::templateVars(null);

        $this->assertSame(
            $this->render('virtualHostConfig-litespeed.blade.php', $this->enterpriseVars()),
            $this->render('virtualHostConfig-litespeed.blade.php', [...$this->enterpriseVars(), ...$none]),
        );
        $this->assertSame(
            $this->render('virtualHostConfig-openlitespeed.blade.php', $this->openlitespeedVars()),
            $this->render('virtualHostConfig-openlitespeed.blade.php', [...$this->openlitespeedVars(), ...$none]),
        );
    }

    public function test_only_an_account_under_a_shared_zone_needs_the_prepend(): void
    {
        $this->assertTrue(LiteSpeedPhpCookieIsolation::isNeeded($this->sharedScope()));
        $this->assertFalse(LiteSpeedPhpCookieIsolation::isNeeded(CookieScope::of($this->zones(), ['shop.com', 'www.shop.com'], ['shop.com', 'www.shop.com'], false)));
    }

    public function test_the_prepend_matches_with_the_patterns_the_nginx_and_apache_rules_use(): void
    {
        $scope = $this->sharedScope();

        $this->assertSame([
            'shared_parents' => ['panelalpha.online'],
            'exposed' => '~^'.CookieIsolation::alternation([self::NAME]).'(?::\d+)?$~i',
            'neighbour' => '~'.CookieIsolation::neighbourRequestPattern($scope->own).'~i',
        ], LiteSpeedPhpCookieIsolation::scopeData($scope));
    }

    public function test_the_prepend_narrows_a_cookie_as_the_nginx_filter_does(): void
    {
        $library = (string) file_get_contents(LiteSpeedPhpCookieIsolation::libraryPath());
        $filter = (string) file_get_contents(dirname(base_path()).'/templates/webserver-config/nginx/njs/cookie-isolation.js');

        $this->assertStringContainsString("'/;\\s*domain\\s*=\\s*\"?([^\";]*)\"?/i'", $library);
        $this->assertStringContainsString('/;\\s*domain\\s*=\\s*"?([^";]*)"?/gi', $filter);
    }

    public function test_the_rendered_prepend_is_php_that_installs_the_scope_and_then_chains(): void
    {
        $prepend = LiteSpeedPhpCookieIsolation::prepend($this->sharedScope());
        $file = tempnam(sys_get_temp_dir(), 'pa-prepend-');
        file_put_contents((string) $file, $prepend);

        try {
            $lint = new Process([PHP_BINARY, '-l', (string) $file]);
            $lint->run();
            $this->assertSame(0, $lint->getExitCode(), $lint->getOutput().$lint->getErrorOutput());
        } finally {
            @unlink((string) $file);
        }

        $this->assertStringStartsWith('<?php', $prepend);
        $this->assertSame(1, substr_count($prepend, 'namespace PanelAlpha\\CookieIsolation;'));
        $this->assertStringContainsString("'shared_parents' => \n  array (\n    0 => 'panelalpha.online',", $prepend);
        $this->assertLessThan(strpos($prepend, 'require chainedPrepend(__FILE__);'), strpos($prepend, 'install(array ('));
    }

    public function test_the_prepend_lives_at_the_top_of_the_root_owned_home(): void
    {
        $this->assertSame(self::PREPEND, LiteSpeedPhpCookieIsolation::path('/home/', 'shop'));
    }

    public function test_open_basedir_decides_whether_php_may_open_the_prepend(): void
    {
        $this->assertTrue(LiteSpeedPhpCookieIsolation::openBasedirAllows('', self::PREPEND));
        $this->assertTrue(LiteSpeedPhpCookieIsolation::openBasedirAllows('/home/shop/', self::PREPEND));
        $this->assertTrue(LiteSpeedPhpCookieIsolation::openBasedirAllows('/tmp:/home/shop', self::PREPEND));
        $this->assertFalse(LiteSpeedPhpCookieIsolation::openBasedirAllows('/home/shop/'.self::NAME.'/public_html:/tmp', self::PREPEND));
        $this->assertFalse(LiteSpeedPhpCookieIsolation::openBasedirAllows('/var/www/:.', self::PREPEND));
    }

    public function test_the_last_open_basedir_of_a_htaccess_counts(): void
    {
        $this->assertSame('', LiteSpeedPhpCookieIsolation::htaccessOpenBasedir("RewriteEngine On\n# php_value open_basedir /tmp\nphp_value memory_limit 64M\n"));
        $this->assertSame('/tmp', LiteSpeedPhpCookieIsolation::htaccessOpenBasedir("php_value open_basedir /home/shop\n  PHP_Value\topen_basedir /tmp\r\n"));
        $this->assertSame('/a b:/tmp', LiteSpeedPhpCookieIsolation::htaccessOpenBasedir("<IfModule Litespeed>\nphp_value open_basedir \"/a b:/tmp\"\n</IfModule>\n"));
        $this->assertSame('/tmp', LiteSpeedPhpCookieIsolation::htaccessOpenBasedir("php_admin_value open_basedir '/tmp'"));
    }

    private function sharedScope(): CookieScope
    {
        return CookieScope::of($this->zones(), [self::NAME], [self::NAME, 'shop.example.com'], false);
    }

    private function zones(): NamingZones
    {
        return NamingZones::of(['panelalpha.online', 'panelalpha.direct', 'sites.example.com']);
    }

    /** @return array<string, mixed> */
    private function enterpriseVars(): array
    {
        return [
            'user' => 'shop',
            'domain' => self::NAME,
            'relative_document_root' => '/public_html',
            'suspended' => false,
            'php_port' => '9000',
            'lsphp_max_conns' => 35,
            'cache_engine' => '7',
            'cache_store_path' => '/opt/engine/data/lscache',
            'cache_check_public' => '1',
            'cache_check_private' => '1',
        ];
    }

    /** @return array<string, mixed> */
    private function openlitespeedVars(): array
    {
        return [
            'user' => 'shop',
            'domain' => self::NAME,
            'aliases' => [],
            'relative_document_root' => '/public_html',
            'suspended' => false,
            'php_port' => '9000',
            'lsphp_max_conns' => 35,
            'cache_enabled' => '1',
            'cache_store_path' => '/opt/engine/data/lscache',
        ];
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    private function render(string $template, array $vars): string
    {
        return Blade::render((string) file_get_contents(dirname(base_path()).'/templates/'.$template), $vars);
    }
}
