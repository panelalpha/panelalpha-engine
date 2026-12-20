<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Maintenance;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Contract for named maintenance-mode operations: enabled body, set resource
 * body, failure as Exception, and the WP-CLI argv including resolved --path.
 * Status treats a silent non-zero is-active exit as enabled=false, and one with an error as a failure.
 * Set reads the state back, since WP-CLI reports success either way.
 */
class MaintenanceTest extends TestCase
{
    /** WP-CLI 2.x on PHP 8.4 prints its own deprecations to stdout before the error. */
    private const WP_CLI_DEPRECATION = "Deprecated: Mustache_Engine::loadSource(): Implicitly marking parameter \$context as nullable is deprecated, the explicit nullable type must be used instead in phar:///usr/local/bin/wp/vendor/mustache/mustache/src/Mustache/Engine.php on line 790\n";

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_get_returns_enabled_true_when_is_active_exits_zero(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $body = $maintenance->get();

        $this->assertSame(
            ['maintenance-mode', 'is-active', '--path=/home/alice/example.test/public_html'],
            $sequence[0]
        );
        $this->assertSame(['enabled' => true], $body);
    }

    /** A crashed update leaves .maintenance behind; WordPress serves the site again ten minutes after its $upgrading. */
    public function test_get_reports_a_maintenance_file_wordpress_ignores_as_off(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner($sequence, results: [
            ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ['exit_code' => 0, 'stdout' => "NOISE-LINE\npanelalpha-maintenance:off", 'stderr' => ''],
        ]);

        $this->assertSame(['enabled' => false], $maintenance->get());
        $this->assertSame(['eval', Maintenance::honouredCode(), '--path=/home/alice/example.test/public_html'], $sequence[1]);
    }

    public function test_get_keeps_the_file_on_when_wordpress_honours_it_or_cannot_be_asked(): void
    {
        foreach ([
            ['exit_code' => 0, 'stdout' => "\npanelalpha-maintenance:on", 'stderr' => ''],
            ['exit_code' => 255, 'stdout' => '', 'stderr' => 'PHP Fatal error: broken plugin'],
        ] as $answer) {
            $sequence = [];
            $maintenance = $this->maintenanceWithFakeRunner($sequence, results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                $answer,
            ]);

            $this->assertSame(['enabled' => true], $maintenance->get(), $answer['stdout']);
        }
    }

    /** The check reads the file as wp_is_maintenance_mode() does: $upgrading less than ten minutes old, or in the future. */
    public function test_the_check_honours_a_recent_or_pinned_maintenance_file_only(): void
    {
        $dir = sys_get_temp_dir().'/maint-honoured-'.bin2hex(random_bytes(4)).'/';
        mkdir($dir);
        try {
            foreach ([
                'missing' => [null, 'off'],
                'left by a crashed update' => ['<?php $upgrading = time() - 10000;', 'off'],
                'ten minutes old' => ['<?php $upgrading = time() - 600;', 'off'],
                'without a date' => ['<?php ', 'off'],
                'from a running update' => ['<?php $upgrading = time() - 30;', 'on'],
                'turned on by the engine' => [sprintf('<?php $upgrading = %d;', Maintenance::PINNED_UPGRADING), 'on'],
            ] as $case => [$file, $expected]) {
                @unlink($dir.'.maintenance');
                if ($file !== null) {
                    file_put_contents($dir.'.maintenance', $file);
                }
                ob_start();
                (static function (string $code): void {
                    eval($code);
                })(str_replace('ABSPATH', var_export($dir, true), Maintenance::honouredCode()));
                $this->assertSame('panelalpha-maintenance:'.$expected, trim((string) ob_get_clean()), $case);
            }
        } finally {
            @unlink($dir.'.maintenance');
            @rmdir($dir);
        }
    }

    public function test_get_fails_where_there_is_no_wordpress(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: This does not seem to be a WordPress installation.\n"],
            ],
        );

        try {
            $maintenance->get();
            $this->fail('A read where there is no WordPress answered a state.');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('does not seem to be a WordPress installation', $e->getMessage());
        }
    }

    public function test_get_returns_enabled_false_when_is_active_exits_nonzero(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $body = $maintenance->get();

        $this->assertSame(['enabled' => false], $body);
    }

    public function test_get_ignores_php_deprecations_beside_a_silent_off(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "PHP Deprecated:  Creation of dynamic property Foo::\$bar is deprecated in /home/alice/example.test/public_html/wp-content/plugins/foo/foo.php on line 12\nDeprecated: Return type of Bar::count() should either be compatible with Countable::count(): int in /home/alice/example.test/public_html/wp-content/plugins/foo/bar.php on line 7\nWarning: Undefined array key \"x\" in /home/alice/example.test/public_html/wp-content/themes/t/functions.php on line 3\n"],
            ],
        );

        $this->assertSame(['enabled' => false], $maintenance->get());
    }

    public function test_get_ignores_timestamped_php_deprecations_beside_a_silent_off(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "[17-Nov-2026 10:00:00 UTC] PHP Deprecated:  Foo is deprecated in /a/b.php on line 1\n"],
            ],
        );

        $this->assertSame(['enabled' => false], $maintenance->get());
    }

    public function test_get_still_fails_when_a_real_error_follows_php_deprecations(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "PHP Deprecated:  Foo is deprecated in /a/b.php on line 1\nError: This does not seem to be a WordPress installation.\n"],
            ],
        );

        $this->expectException(WordPressException::class);
        $maintenance->get();
    }

    public function test_get_still_fails_on_a_php_fatal_error(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "PHP Fatal error:  Uncaught Error: Call to undefined function x() in /a/b.php on line 4\n"],
            ],
        );

        $this->expectException(WordPressException::class);
        $maintenance->get();
    }

    public function test_set_deactivate_works_when_the_read_back_prints_php_deprecations(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'Success: Deactivated Maintenance mode.', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "PHP Deprecated:  Foo is deprecated in /a/b.php on line 1\n"],
            ],
        );

        $this->assertSame(['enabled' => false, 'message' => 'Success: Deactivated Maintenance mode.'], $maintenance->set(false));
    }

    public function test_get_with_explicit_path(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner($sequence, path: '/home/alice/other.test/public_html');

        $maintenance->get();

        $this->assertSame('--path=/home/alice/other.test/public_html', $sequence[0][2]);
    }

    public function test_set_activate_passes_argv_and_returns_body(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "Success: Maintenance mode activated.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $body = $maintenance->set(true);

        $this->assertSame(
            [
                ['maintenance-mode', 'activate', '--path=/home/alice/example.test/public_html'],
                ['eval', Maintenance::pinCode(), '--path=/home/alice/example.test/public_html'],
                ['maintenance-mode', 'is-active', '--path=/home/alice/example.test/public_html'],
            ],
            $sequence
        );
        $this->assertSame(
            ['enabled' => true, 'message' => 'Success: Maintenance mode activated.'],
            $body
        );
    }

    public function test_set_deactivate_passes_argv_and_returns_body(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'Success: Maintenance mode deactivated.', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $body = $maintenance->set(false);

        $this->assertSame(
            [
                ['maintenance-mode', 'deactivate', '--path=/home/alice/example.test/public_html'],
                ['maintenance-mode', 'is-active', '--path=/home/alice/example.test/public_html'],
            ],
            $sequence
        );
        $this->assertSame(
            ['enabled' => false, 'message' => 'Success: Maintenance mode deactivated.'],
            $body
        );
    }

    public function test_set_nonzero_exit_throws_with_command_output(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                [
                    'exit_code' => 1,
                    'stdout' => 'Error: Could not activate maintenance mode.',
                    'stderr' => '',
                ],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        try {
            $maintenance->set(true);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Could not activate maintenance mode.', $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    public function test_activating_a_site_already_in_maintenance_mode_succeeds(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => self::WP_CLI_DEPRECATION, 'stderr' => "Error: Maintenance mode already activated.\n"],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $this->assertSame(['enabled' => true, 'message' => 'Maintenance mode already activated.'], $maintenance->set(true));
        $this->assertSame('is-active', $sequence[1][1]);
    }

    public function test_deactivating_a_site_not_in_maintenance_mode_succeeds(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: Maintenance mode already deactivated.\n"],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $this->assertSame(['enabled' => false, 'message' => 'Maintenance mode already deactivated.'], $maintenance->set(false));
    }

    public function test_a_failed_set_names_the_error_without_the_php_deprecations_before_it(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => self::WP_CLI_DEPRECATION, 'stderr' => "Error: Could not create the .maintenance file.\n"],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        try {
            $maintenance->set(true);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Could not create the .maintenance file.', $e->getMessage());
        }
    }

    public function test_a_failed_set_whose_read_back_fails_too_keeps_its_own_error(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: This does not seem to be a WordPress installation.\n"],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: This does not seem to be a WordPress installation.\n"],
            ],
        );

        try {
            $maintenance->set(false);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('Error: This does not seem to be a WordPress installation.', $e->getMessage());
        }
    }

    /** PHP diagnostics name internal paths (phar://), so they are never the message. */
    public function test_output_that_is_only_php_diagnostics_is_the_generic_message(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 255, 'stdout' => self::WP_CLI_DEPRECATION, 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        try {
            $maintenance->set(true);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame('WP-CLI command failed.', $e->getMessage());
        }
    }

    public function test_set_fails_when_wp_cli_reported_success_but_maintenance_mode_stayed_off(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => "Enabling Maintenance mode...\nSuccess: Activated Maintenance mode.\n", 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
            ],
        );

        try {
            $maintenance->set(true);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringStartsWith('Maintenance mode is still off although WP-CLI reported success', $e->getMessage());
            $this->assertStringContainsString('could not create .maintenance', $e->getMessage());
        }
    }

    public function test_set_fails_when_wp_cli_reported_success_but_maintenance_mode_stayed_on(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => 'Success: Deactivated Maintenance mode.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        try {
            $maintenance->set(false);
            $this->fail('Expected WordPressException');
        } catch (WordPressException $e) {
            $this->assertStringStartsWith('Maintenance mode is still on although WP-CLI reported success', $e->getMessage());
            $this->assertStringContainsString('could not remove .maintenance', $e->getMessage());
        }
    }

    /**
     * WordPress stops honouring a .maintenance whose $upgrading is ten minutes old (wp_is_maintenance_mode()), so a
     * mode turned on as a setting would silently end; the file is dated in the future instead.
     */
    public function test_activate_dates_the_maintenance_file_so_wordpress_keeps_honouring_it(): void
    {
        $code = Maintenance::pinCode();
        $this->assertStringContainsString('ABSPATH . ".maintenance"', $code);
        $this->assertStringContainsString('WP_CLI::error', $code);

        $dir = sys_get_temp_dir().'/maint-pin-'.bin2hex(random_bytes(4)).'/';
        mkdir($dir);
        try {
            (static function (string $code): void {
                eval($code);
            })(str_replace('ABSPATH', var_export($dir, true), $code));
            $upgrading = null;
            require $dir.'.maintenance';
            $this->assertSame(Maintenance::PINNED_UPGRADING, $upgrading);
            $this->assertLessThan(600, time() - $upgrading, 'wp_is_maintenance_mode() keeps serving the page');
            $this->assertGreaterThan(time() + 50 * 365 * 86400, $upgrading);
        } finally {
            @unlink($dir.'.maintenance');
            @rmdir($dir);
        }
    }

    /** The site and an SSO link with a dead token keep the maintenance page, so the owner can still reach wp-admin. */
    public function test_the_maintenance_file_lets_wp_admin_and_the_sso_link_through_and_nothing_else(): void
    {
        $dir = sys_get_temp_dir().'/maint-pass-'.bin2hex(random_bytes(4)).'/';
        mkdir($dir);
        try {
            (static function (string $code): void {
                eval($code);
            })(str_replace('ABSPATH', var_export($dir, true), Maintenance::pinCode()));
            file_put_contents($dir.'wordpress.php', self::WORDPRESS_STAND_IN);

            $served = [];
            foreach (['front page', 'wp-admin', 'wp-login.php', 'sso link', 'sso link with a dead token'] as $request) {
                exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $dir.'wordpress.php', $dir.'.maintenance', $request])), $output);
                $served[$request] = trim((string) end($output));
                $output = [];
            }

            $this->assertSame([
                'front page' => 'maintenance page',
                'wp-admin' => 'page',
                'wp-login.php' => 'page',
                'sso link' => 'logged in, sent to wp-admin',
                'sso link with a dead token' => 'maintenance page',
            ], $served);
        } finally {
            @unlink($dir.'wordpress.php');
            @unlink($dir.'.maintenance');
            @rmdir($dir);
        }
    }

    /** The in-update re-pin writes the same file, so a mode put back after an update still lets wp-admin through. */
    public function test_the_in_process_pin_writes_the_file_that_lets_wp_admin_through(): void
    {
        $this->assertStringContainsString('enable_maintenance_mode', Maintenance::keepPinnedCode());
        $this->assertStringContainsString('enable_maintenance_mode', Maintenance::pinCode());
    }

    /**
     * What WordPress does with .maintenance: wp_maintenance() requires it in wp_is_maintenance_mode() and asks the
     * `enable_maintenance_mode` filter, before plugins load; the SSO must-use plugin reads its token on `init`.
     * $argv[1] the file, $argv[2] the request.
     */
    private const WORDPRESS_STAND_IN = <<<'PHP'
        <?php
        $GLOBALS['hooks'] = [];
        function add_filter($hook, $callback, $priority = 10) { $GLOBALS['hooks'][$hook][$priority][] = $callback; }
        function add_action($hook, $callback, $priority = 10) { add_filter($hook, $callback, $priority); }
        function apply_filters($hook, $value) { $byPriority = $GLOBALS['hooks'][$hook] ?? []; ksort($byPriority); foreach ($byPriority as $callbacks) { foreach ($callbacks as $callback) { $value = $callback($value); } } return $value; }
        function do_action($hook) { apply_filters($hook, null); }
        function wp_is_maintenance_mode() { global $upgrading; require $GLOBALS['file']; if (time() - $upgrading >= 600) { return false; } return apply_filters('enable_maintenance_mode', true); }
        function wp_maintenance() { if (wp_is_maintenance_mode()) { echo "maintenance page", PHP_EOL; exit; } }
        $GLOBALS['file'] = $argv[1];
        $request = $argv[2];
        $_SERVER['SCRIPT_FILENAME'] = $request === 'wp-login.php' ? '/var/www/html/wp-login.php' : '/var/www/html/index.php';
        if ($request === 'wp-admin') { define('WP_ADMIN', true); $_SERVER['SCRIPT_FILENAME'] = '/var/www/html/wp-admin/index.php'; }
        if (str_starts_with($request, 'sso link')) { $_REQUEST['panelalpha_sso'] = '4102444800_token'; }
        wp_maintenance();
        add_action('init', static function () use ($request) { if ($request === 'sso link') { echo "logged in, sent to wp-admin", PHP_EOL; exit; } });
        do_action('init');
        echo "page", PHP_EOL;
        PHP;

    /** A plugin, theme or core update deletes .maintenance when it ends; a mode that was on is put back. */
    public function test_kept_across_puts_back_a_mode_the_update_ended(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: Activated Maintenance mode.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        $this->assertSame('updated', $maintenance->keptAcross(fn (): string => 'updated'));

        $this->assertSame(
            [
                ['maintenance-mode', 'is-active'],
                ['maintenance-mode', 'is-active'],
                ['maintenance-mode', 'activate'],
                ['eval', Maintenance::pinCode()],
                ['maintenance-mode', 'is-active'],
            ],
            array_map(fn (array $args): array => array_slice($args, 0, -1), $sequence),
        );
    }

    /** The update command itself gets the --exec that re-pins .maintenance inside its process; a mode that was off gets none. */
    public function test_kept_across_hands_the_update_the_in_process_pin_only_when_the_mode_was_on(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );
        $this->assertSame(['--exec='.Maintenance::keepPinnedCode()], $maintenance->keptAcross(fn (array $keep): array => $keep));

        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => '', 'stderr' => '']],
        );
        $this->assertSame([], $maintenance->keptAcross(fn (array $keep): array => $keep));
    }

    /**
     * WordPress's upgrader deletes .maintenance at its end and the engine's put-back runs only after the command, so
     * the site served pages for seconds in between. The --exec code puts the dated file back on the hooks the
     * upgrader fires right after its delete, and leaves a file that is there alone.
     */
    public function test_the_in_process_pin_rewrites_a_deleted_maintenance_file_on_the_upgrader_hooks(): void
    {
        if (! class_exists('WP_CLI', false)) {
            eval('class WP_CLI { public static array $hooks = []; public static function add_wp_hook($tag, $callback, $priority = 10, $args = 1) { self::$hooks[] = [$tag, $callback, $priority]; } }');
        }
        \WP_CLI::$hooks = [];
        $dir = sys_get_temp_dir().'/maint-keep-'.bin2hex(random_bytes(4)).'/';
        mkdir($dir);
        try {
            (static function (string $code): void {
                eval($code);
            })(str_replace('ABSPATH', var_export($dir, true), Maintenance::keepPinnedCode()));

            $this->assertSame(
                ['update_feedback', '_core_updated_successfully', 'upgrader_process_complete'],
                array_column(\WP_CLI::$hooks, 0),
            );
            foreach (\WP_CLI::$hooks as [$hook, $callback, $priority]) {
                $this->assertSame(PHP_INT_MIN, $priority, $hook.' runs before every other callback');
                @unlink($dir.'.maintenance');
                $this->assertSame('passed through', $callback('passed through'));
                $upgrading = null;
                require $dir.'.maintenance';
                $this->assertSame(Maintenance::PINNED_UPGRADING, $upgrading, $hook);
            }

            file_put_contents($dir.'.maintenance', '<?php $upgrading = 1; ?>');
            (\WP_CLI::$hooks[0][1])();
            $this->assertSame('<?php $upgrading = 1; ?>', file_get_contents($dir.'.maintenance'), 'a file that is there is left alone');
        } finally {
            @unlink($dir.'.maintenance');
            @rmdir($dir);
        }
    }

    public function test_kept_across_leaves_a_mode_that_was_off_alone(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [['exit_code' => 1, 'stdout' => '', 'stderr' => '']],
        );

        $maintenance->keptAcross(fn (): null => null);

        $this->assertCount(1, $sequence, 'only the read before the update');
    }

    public function test_kept_across_puts_the_mode_back_after_a_failed_update_and_keeps_its_error(): void
    {
        $sequence = [];
        $maintenance = $this->maintenanceWithFakeRunner(
            $sequence,
            results: [
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => 'Success: Activated Maintenance mode.', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
            ],
        );

        try {
            $maintenance->keptAcross(function (): never {
                throw new WordPressException('Error: Download failed.');
            });
            $this->fail('The update\'s failure was swallowed.');
        } catch (WordPressException $e) {
            $this->assertSame('Error: Download failed.', $e->getMessage());
        }
        $this->assertSame(['maintenance-mode', 'activate'], array_slice($sequence[2], 0, 2));
    }

    /**
     * @param  list<list<string>>  $sequence
     * @param  list<array{exit_code: int, stdout: string, stderr: string}>  $results
     */
    private function maintenanceWithFakeRunner(
        array &$sequence,
        array $results = [['exit_code' => 0, 'stdout' => '', 'stderr' => '']],
        ?string $path = null,
    ): Maintenance {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $call = 0;
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use (&$sequence, &$call, $results): array {
                $sequence[] = $args;
                $result = $results[$call] ?? ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
                $call++;

                return $result;
            });
        $user->shouldReceive('project')->andReturn($project);
        $user->shouldReceive('getMainDomain')->andReturn($this->domain('/example.test/public_html'));

        return new Maintenance(WpCli::for($user, $path));
    }

    private function domain(string $documentRoot): Domain
    {
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn($documentRoot);

        return $domain;
    }
}
