<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\System\Project\PhpHosting\WordPress\ConfigWriteGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * WP-CLI writes wp-config.php in place, so a write the disk limit stopped left it empty: the site answered 500 for good
 * and its database password was gone. Run with the bundled WP-CLI on a minimal install.
 */
class ConfigWriteGuardTest extends TestCase
{
    /** What WP-CLI's config transformer does at the limit: the file is cut short, then the command fails. */
    private const FAILED_WRITE = 'WP_CLI::add_hook("before_invoke:config set", static function (): void {'
        .' file_put_contents(ABSPATH . "wp-config.php", ""); WP_CLI::error("Could not process the \'wp-config.php\' transformation. Reason: Failed to update the config file."); });';

    private string $dir = '';

    private string $original = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-config-guard-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/site/wp-includes', 0700, true);
        mkdir($this->dir.'/home', 0700);
        file_put_contents($this->dir.'/site/wp-includes/version.php', "<?php\n\$wp_version = '7.2';\n");
        $this->wp(['config', 'create', '--dbname=shop', '--dbuser=shop', '--dbpass=secret', '--skip-check'])->mustRun();
        chmod($this->config(), 0600);
        $this->original = (string) file_get_contents($this->config());
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_a_change_whose_write_fails_puts_wp_config_back_as_it_was(): void
    {
        $run = $this->wp(['--exec='.self::FAILED_WRITE, 'config', 'set', 'WP_DEBUG', 'true', '--raw'], guarded: true);
        $run->run();

        $this->assertSame(1, $run->getExitCode());
        $this->assertSame($this->original, file_get_contents($this->config()), 'not empty, not cut short');
        $this->assertSame(0600, fileperms($this->config()) & 0777);
        $this->assertStringContainsString('wp-config.php was put back as it was before the change', $run->getErrorOutput());
        $this->assertSame([], $this->keptCopies());
    }

    /** A file size limit below wp-config.php's size stops the copy as the disk limit does. */
    public function test_a_change_that_cannot_copy_wp_config_first_changes_nothing(): void
    {
        $run = new Process(['sh', '-c', 'trap "" XFSZ; ulimit -f 2; exec "$@"', 'sh', ...$this->command(['config', 'set', 'WP_DEBUG', 'true', '--raw'], guarded: true)], null, ['HOME' => $this->dir.'/home']);
        $run->run();

        $this->assertGreaterThan(2048, strlen($this->original));
        $this->assertSame(1, $run->getExitCode());
        $this->assertStringContainsString('wp-config.php could not be copied before the change, so nothing was changed', $run->getErrorOutput());
        $this->assertSame($this->original, file_get_contents($this->config()));
        $this->assertSame([], $this->keptCopies());
    }

    public function test_a_change_that_is_written_leaves_no_copy_behind(): void
    {
        $this->wp(['config', 'set', 'PA_TEST', 'x2'], guarded: true)->mustRun();

        $this->assertStringContainsString("define( 'PA_TEST', 'x2' );", (string) file_get_contents($this->config()));
        $this->assertSame(0600, fileperms($this->config()) & 0777);
        $this->assertSame([], $this->keptCopies());
    }

    public function test_a_change_refused_before_writing_leaves_the_file_itself_untouched(): void
    {
        $inode = fileinode($this->config());

        $run = $this->wp(['config', 'delete', 'NOT_DEFINED'], guarded: true);
        $run->run();

        $this->assertSame(1, $run->getExitCode());
        clearstatcache();
        $this->assertSame($inode, fileinode($this->config()));
        $this->assertSame([], $this->keptCopies());
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function commands(): iterable
    {
        yield 'config set' => [['config', 'set', 'WP_DEBUG', 'true', '--raw'], true];
        yield 'config delete' => [['config', 'delete', 'WP_DEBUG'], true];
        yield 'config create' => [['config', 'create', '--force', '--dbname=x'], true];
        yield 'config shuffle-salts' => [['config', 'shuffle-salts'], true];
        yield 'config get' => [['config', 'get', 'DB_NAME'], false];
        yield 'config list' => [['config', 'list', '--format=json'], false];
        yield 'a plugin named set' => [['plugin', 'install', 'set'], false];
    }

    /** @param  list<string>  $args */
    #[DataProvider('commands')]
    public function test_only_commands_that_write_wp_config_are_guarded(array $args, bool $guarded): void
    {
        $this->assertSame($guarded ? 1 : 0, count(ConfigWriteGuard::execFor([...$args, '--path=/home/alice/shop.test/public_html'])));
    }

    /** @param  list<string>  $args */
    private function wp(array $args, bool $guarded = false): Process
    {
        return new Process($this->command($args, $guarded), null, ['HOME' => $this->dir.'/home']);
    }

    /**
     * @param  list<string>  $args
     * @return list<string>
     */
    private function command(array $args, bool $guarded): array
    {
        $phar = dirname(base_path()).'/templates/user-config/wp-cli/wp-cli.phar';
        $guard = $guarded ? ConfigWriteGuard::execFor($args) : [];

        $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['--allow-root'] : [];

        return [PHP_BINARY, '-d', 'display_errors=stderr', $phar, '--path='.$this->dir.'/site', ...$asRoot, ...$guard, ...$args];
    }

    private function config(): string
    {
        return $this->dir.'/site/wp-config.php';
    }

    /** @return list<string> */
    private function keptCopies(): array
    {
        return array_values(preg_grep('/^\.wp-config-kept-/', (array) scandir($this->dir.'/site')) ?: []);
    }
}
