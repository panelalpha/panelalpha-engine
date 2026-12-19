<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Exceptions\ProblemException;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\ExtensionPackage;
use App\System\Project\PhpHosting\WordPress\Migration\AccountFileCopy;
use App\System\Project\PhpHosting\WordPress\PackageHandover;
use App\System\Project\PhpHosting\WordPress\PackageInstall;
use App\System\Project\PhpHosting\WordPress\PackageSource;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use Tests\Support\LocalRoot;
use Tests\TestCase;
use ZipArchive;

/**
 * A ZIP that is not on wordpress.org goes to WP-CLI from a file staged as the account where WP-CLI reads it, is
 * installed over the installed copy with --force, and the staged file is removed whatever happens. The answer says
 * what was installed before and what is installed now.
 */
class PackageInstallTest extends TestCase
{
    private const SITE = '/home/alice/example.test/public_html';

    private const STAGED_ON_PHP_HOSTING = '~^/home/alice/\.panelalpha/wp-packages/[0-9a-f]{24}\.zip$~';

    /** @var list<list<string>> */
    private array $wpCli = [];

    /** @var list<list<string>> */
    private array $execs = [];

    /** @var list<array{version: string, status: string}|null> what is installed before the install, then after */
    private array $states = [];

    private int $installExit = 0;

    private string $zip;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zip = sys_get_temp_dir().'/pa-package-install-test-'.bin2hex(random_bytes(6)).'.zip';
    }

    protected function tearDown(): void
    {
        @unlink($this->zip);
        Mockery::close();
        parent::tearDown();
    }

    public function test_an_active_plugin_is_updated_in_place_and_the_answer_says_from_which_version(): void
    {
        $this->zipWith(['my-plugin/my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.1\n*/"]);
        $this->states = [['version' => '1.0', 'status' => 'active'], ['version' => '1.1', 'status' => 'active']];

        $answer = $this->install(ExtensionPackage::PLUGIN, inContainer: false)->installZip(ExtensionPackage::PLUGIN, $this->zip, 'url', true);

        $this->assertSame([
            'plugin' => 'my-plugin',
            'action' => 'updated',
            'version_before' => '1.0',
            'version_after' => '1.1',
            'status_before' => 'active',
            'status_after' => 'active',
            'message' => 'Success: Installed 1 of 1 plugins.',
        ], $answer);
        $install = $this->wpCli[2];
        $this->assertSame(['plugin', 'install'], array_slice($install, 0, 2));
        $this->assertMatchesRegularExpression(self::STAGED_ON_PHP_HOSTING, $install[2]);
        $this->assertSame(['--force', '--path='.self::SITE], array_slice($install, 3));
        $this->assertSame(['plugin', 'get', 'my-plugin', '--format=json', '--fields=version,status', '--path='.self::SITE], $this->wpCli[1]);
        $this->assertStagedAndRemoved($install[2]);
    }

    public function test_a_plugin_that_was_not_there_is_installed(): void
    {
        $this->zipWith(['my-plugin/my-plugin.php' => "<?php\n/*\nPlugin Name: My Plugin\nVersion: 1.1\n*/"]);
        $this->states = [null, ['version' => '1.1', 'status' => 'inactive']];

        $answer = $this->install(ExtensionPackage::PLUGIN, inContainer: false)->installZip(ExtensionPackage::PLUGIN, $this->zip, 'file', false);

        $this->assertSame(['installed', null, '1.1', null, 'inactive'], [
            $answer['action'], $answer['version_before'], $answer['version_after'], $answer['status_before'], $answer['status_after'],
        ]);
        $this->assertNotContains('--force', $this->wpCli[1]);
    }

    public function test_a_theme_is_installed_from_its_zip_the_same_way(): void
    {
        $this->zipWith(['my-theme/style.css' => "/*\nTheme Name: My Theme\nVersion: 2.0\n*/"]);
        $this->states = [['version' => '1.9', 'status' => 'parent'], ['version' => '2.0', 'status' => 'parent']];

        $answer = $this->install(ExtensionPackage::THEME, inContainer: false)->installZip(ExtensionPackage::THEME, $this->zip, 'url', true);

        $this->assertSame('my-theme', $answer['theme']);
        $this->assertSame(['updated', '1.9', '2.0'], [$answer['action'], $answer['version_before'], $answer['version_after']]);
        $this->assertSame(['theme', 'install'], array_slice($this->wpCli[2], 0, 2));
    }

    public function test_in_the_project_containers_the_zip_goes_through_the_checkout_mounted_at_var_www_html(): void
    {
        $this->zipWith(['my-plugin/my-plugin.php' => "<?php\n/* Plugin Name: My Plugin */"]);
        $this->states = [null, ['version' => '1.1', 'status' => 'inactive']];

        $this->install(ExtensionPackage::PLUGIN, inContainer: true)->installZip(ExtensionPackage::PLUGIN, $this->zip, 'url', true);

        $staged = $this->wpCli[1][2];
        $this->assertMatchesRegularExpression('~^/var/www/html/\.panelalpha-wp-packages/[0-9a-f]{24}\.zip$~', $staged);
        $journal = $this->journal();
        $this->assertStringContainsString('account.removeFileBelow -- 1001 1001 /home/alice project/.panelalpha-wp-packages '.basename($staged), $journal);
        $this->assertStringNotContainsString('.panelalpha/wp-packages', $journal);
    }

    public function test_a_failed_install_keeps_the_wp_cli_error_and_still_removes_the_staged_zip(): void
    {
        $this->zipWith(['my-plugin/my-plugin.php' => "<?php\n/* Plugin Name: My Plugin */"]);
        $this->states = [['version' => '1.0', 'status' => 'active']];
        $this->installExit = 1;

        try {
            $this->install(ExtensionPackage::PLUGIN, inContainer: false)->installZip(ExtensionPackage::PLUGIN, $this->zip, 'url', true);
            $this->fail('a plugin WP-CLI could not install must fail');
        } catch (WordPressException $e) {
            $this->assertSame("Error: The package could not be installed. PCLZIP_ERR_BAD_FORMAT\nInstalling the plugin...", $e->getMessage());
        }

        $this->assertCount(3, $this->wpCli);
        $this->assertStagedAndRemoved($this->wpCli[2][2]);
    }

    public function test_a_zip_that_is_no_plugin_runs_no_wp_cli_at_all(): void
    {
        $this->zipWith(['readme.txt' => 'not a plugin']);

        try {
            $this->install(ExtensionPackage::PLUGIN, inContainer: false)->installZip(ExtensionPackage::PLUGIN, $this->zip, 'file', true);
            $this->fail('a ZIP with no plugin must be refused');
        } catch (ProblemException $e) {
            $this->assertSame('file_not_a_package', $e->problems[0]['code']);
        }

        $this->assertSame([], $this->wpCli);
        $this->assertSame([], $this->execs);
    }

    /** A project file the install refuses, even wp-config.php, stays where it was: only an installed package goes. */
    public function test_a_project_file_that_is_no_package_is_refused_and_left_in_the_project(): void
    {
        $home = $this->projectHome(['wp-config.php' => "<?php\ndefine('DB_NAME', 'wordpress');\n"]);
        $removed = [];

        try {
            $this->installFromHome($home, $removed)->install(ExtensionPackage::PLUGIN, PackageSource::file('wp-config.php'), false);
            $this->fail('a file that is no plugin must be refused');
        } catch (ProblemException $e) {
            $this->assertSame('file_not_a_package', $e->problems[0]['code']);
        }

        $this->assertSame([], $removed);
        $this->assertSame([], $this->wpCli);
    }

    public function test_a_project_file_that_installs_is_removed_from_the_project(): void
    {
        $this->zipWith(['my-plugin/my-plugin.php' => "<?php\n/* Plugin Name: My Plugin */"]);
        $home = $this->projectHome(['my-plugin.zip' => (string) file_get_contents($this->zip)]);
        $this->states = [null, ['version' => '1.0', 'status' => 'inactive']];
        $removed = [];

        $answer = $this->installFromHome($home, $removed)->install(ExtensionPackage::PLUGIN, PackageSource::file('my-plugin.zip'), false);

        $this->assertSame('installed', $answer['action']);
        $this->assertSame(['my-plugin.zip'], $removed);
    }

    /** @param  array<string, string>  $files */
    private function projectHome(array $files): string
    {
        $home = sys_get_temp_dir().'/pa-package-home-'.bin2hex(random_bytes(6));
        mkdir($home);
        foreach ($files as $name => $contents) {
            file_put_contents($home.'/'.$name, $contents);
        }
        $this->beforeApplicationDestroyed(static function () use ($home): void {
            LocalRoot::answerByBroker();
            exec('rm -rf '.escapeshellarg($home));
        });
        LocalRoot::answerLocally();

        return $home;
    }

    /**
     * An install on a PHP hosting project whose home is $home, read through the account's file stream as the file
     * manager reads it; what the file manager is asked to remove is recorded in $removed.
     *
     * @param  list<string>  $removed
     */
    private function installFromHome(string $home, array &$removed): PackageInstall
    {
        $files = Mockery::mock(FileManager::class);
        $files->shouldReceive('isInsideHomeFile')->andReturn(true);
        $files->shouldReceive('homeDirPath')->andReturn($home);
        $files->shouldReceive('accountIds')->andReturn([1001, 1001]);
        $files->shouldReceive('remove')->andReturnUsing(function (string $path) use (&$removed): void {
            $removed[] = $path;
        });
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn($home);
        $project->shouldReceive('resolvePath')->andReturnUsing(fn (string $path): string => $home.'/'.ltrim($path, '/'));
        $project->shouldReceive('fileManager')->andReturn($files);
        $project->shouldReceive('runWpCli')->andReturnUsing(fn (array $args): array => $this->answer(ExtensionPackage::PLUGIN, $args));
        $user->shouldReceive('project')->andReturn($project);

        return new PackageInstall(
            $user,
            WpCli::for($user, self::SITE),
            new PackageHandover($user, false, new AccountFileCopy($this->system())),
        );
    }

    private function assertStagedAndRemoved(string $staged): void
    {
        $journal = $this->journal();
        $relative = substr(dirname($staged), strlen('/home/alice/'));
        $this->assertStringContainsString('placeFile', $journal);
        $this->assertStringContainsString("account.removeFileBelow -- 1001 1001 /home/alice {$relative} ".basename($staged), $journal);
        $this->assertGreaterThan(strpos($journal, 'placeFile'), strpos($journal, 'removeFileBelow'));
    }

    /** @param  array<string, string>  $entries */
    private function zipWith(array $entries): void
    {
        @unlink($this->zip);
        $archive = new ZipArchive;
        $archive->open($this->zip, ZipArchive::CREATE);
        foreach ($entries as $name => $contents) {
            $archive->addFromString($name, $contents);
        }
        $archive->close();
    }

    private function install(string $kind, bool $inContainer): PackageInstall
    {
        $user = $this->alice($kind, $inContainer);

        return new PackageInstall(
            $user,
            WpCli::for($user, $inContainer ? null : self::SITE),
            new PackageHandover($user, $inContainer, new AccountFileCopy($this->system())),
        );
    }

    private function journal(): string
    {
        return implode("\n", array_map(static fn (array $argv): string => implode(' ', $argv), $this->execs));
    }

    private function system(): System
    {
        $test = $this;

        return new class($test) extends System
        {
            public function __construct(private readonly PackageInstallTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->recordExec((array) $cmd);

                return '';
            }
        };
    }

    /** @param  list<string>  $argv */
    public function recordExec(array $argv): void
    {
        $this->execs[] = $argv;
    }

    private function alice(string $kind, bool $inContainer): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $user->setDetails(['template' => $inContainer ? 'dind' : 'default', 'UID' => 1001, 'GID' => 1001]);
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(fn (array $args): array => $this->answer($kind, $args));
        $user->shouldReceive('project')->andReturn($project);

        return $user;
    }

    /**
     * @param  list<string>  $args
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function answer(string $kind, array $args): array
    {
        $this->wpCli[] = $args;

        return match ($args[1]) {
            'is-installed' => ['exit_code' => $this->currentState() === null ? 1 : 0, 'stdout' => '', 'stderr' => ''],
            'get' => ['exit_code' => 0, 'stdout' => (string) json_encode($this->currentState()), 'stderr' => ''],
            'install' => $this->installed($kind),
            default => throw new \LogicException('unexpected WP-CLI call '.implode(' ', $args)),
        };
    }

    /** @return array{exit_code: int, stdout: string, stderr: string} */
    private function installed(string $kind): array
    {
        if ($this->installExit !== 0) {
            return ['exit_code' => $this->installExit, 'stdout' => 'Installing the plugin...', 'stderr' => 'Error: The package could not be installed. PCLZIP_ERR_BAD_FORMAT'];
        }
        array_shift($this->states);

        return ['exit_code' => 0, 'stdout' => "Success: Installed 1 of 1 {$kind}s.\n", 'stderr' => ''];
    }

    /** @return array{version: string, status: string}|null */
    private function currentState(): ?array
    {
        return $this->states[0] ?? null;
    }
}
