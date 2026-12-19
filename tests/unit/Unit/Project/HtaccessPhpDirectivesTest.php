<?php

namespace Tests\Unit\Project;

use App\Lib\Project\HtaccessPhpDirectives;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which `.htaccess` lines take a PHP site down on an Apache that runs PHP through PHP-FPM, and when a write warns. */
class HtaccessPhpDirectivesTest extends TestCase
{
    private const MIGRATED = "RewriteEngine On\n"
        ."RewriteRule ^old$ /new [R=301,L]\n"
        ."ErrorDocument 404 /404.html\n"
        ."<Files secret.txt>\n    Require all denied\n</Files>\n"
        ."php_value memory_limit 256M\n"
        ."php_flag display_errors on\n";

    public function test_the_mod_php_directives_are_named_once_in_the_order_they_appear(): void
    {
        $contents = "# php_value in a comment is nothing\n"
            ."  PHP_FLAG display_errors off\n"
            ."php_value upload_max_filesize 64M\r\n"
            ."<Directory x>\n\tphp_admin_value open_basedir none\n</Directory>\n"
            ."php_value post_max_size 64M\n"
            ."php_admin_flag engine on\n"
            ."php_valueX y\n";

        $this->assertSame(
            ['php_flag', 'php_value', 'php_admin_value', 'php_admin_flag'],
            HtaccessPhpDirectives::directivesIn($contents),
        );
    }

    public function test_lines_apache_skips_because_mod_php_is_not_loaded_name_nothing(): void
    {
        $contents = "<IfModule mod_php7.c>\n  php_value memory_limit 256M\n</IfModule>\n"
            ."<IfModule mod_php.c>\n  php_flag display_errors on\n</IfModule>\n"
            ."<IfModule php_module>\n  <IfModule mod_rewrite.c>\n    php_value a b\n  </IfModule>\n</IfModule>\n"
            ."<IfModule \"php8_module\">\n  php_admin_value x y\n</IfModule>\n";

        $this->assertSame([], HtaccessPhpDirectives::directivesIn($contents));
    }

    public function test_a_block_apache_does_run_still_names_them(): void
    {
        $contents = "<IfModule mod_rewrite.c>\n  php_value memory_limit 256M\n</IfModule>\n"
            ."<IfModule !mod_php.c>\n  php_flag display_errors on\n</IfModule>\n";

        $this->assertSame(['php_value', 'php_flag'], HtaccessPhpDirectives::directivesIn($contents));
    }

    public function test_rewrite_and_access_rules_alone_name_nothing(): void
    {
        $this->assertSame([], HtaccessPhpDirectives::directivesIn("RewriteEngine On\nRequire all granted\nphpinfo\n"));
    }

    /** @return array<string, array{string}> */
    public static function apacheServers(): array
    {
        return ['the account container\'s Apache' => ['nginx-proxy'], 'a shared or edge Apache' => ['apache']];
    }

    #[DataProvider('apacheServers')]
    public function test_a_write_on_apache_warns_and_names_the_lines(string $phpWebserver): void
    {
        $warnings = HtaccessPhpDirectives::warnings(self::project('wordpress'), '/home/alice/alice.test/public_html/.htaccess', self::MIGRATED, $phpWebserver);

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('php_value, php_flag', $warnings[0]);
        $this->assertStringContainsString('HTTP 500', $warnings[0]);
    }

    /** @return array<string, array{string}> */
    public static function serversThatDoNotFail(): array
    {
        return ['OpenLiteSpeed' => ['openlitespeed'], 'LiteSpeed' => ['litespeed'], 'nginx' => ['nginx']];
    }

    #[DataProvider('serversThatDoNotFail')]
    public function test_no_warning_where_the_lines_do_not_fail_the_site(string $phpWebserver): void
    {
        $this->assertSame([], HtaccessPhpDirectives::warnings(self::project('wordpress'), '/home/alice/a.test/public_html/.htaccess', self::MIGRATED, $phpWebserver));
    }

    public function test_no_warning_for_another_file_or_a_docker_project(): void
    {
        $this->assertSame([], HtaccessPhpDirectives::warnings(self::project('wordpress'), '/home/alice/a.test/public_html/notes.txt', self::MIGRATED, 'apache'));
        $this->assertSame([], HtaccessPhpDirectives::warnings(self::project('dind'), '/home/alice/a.test/public_html/.htaccess', self::MIGRATED, 'apache'));
    }

    private static function project(string $template): User
    {
        $user = new User;
        $user->username = 'alice';
        $user->details = ['template' => $template];

        return $user;
    }
}
