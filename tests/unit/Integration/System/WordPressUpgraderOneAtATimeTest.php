<?php

namespace Tests\Integration\System;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Plugins;
use App\System\Project\PhpHosting\WordPress\Themes;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Every plugin, theme, language or core install and update starts by emptying the site's wp-content/upgrade/, where
 * the others unpack their packages (WP_Upgrader::unpack_package), so they run one at a time per project, and one that
 * cannot get its turn is refused with 409 instead of being run on top of the other.
 *
 * Another request's install is the project's upgrader lock held from outside, as a second PHP worker holds it.
 */
class WordPressUpgraderOneAtATimeTest extends TestCase
{
    /** @var list<list<string>> the WP-CLI commands the fake site ran */
    private array $ran = [];

    /** @var (callable(): void)|null */
    private $whileRunning = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wordpress.upgrader_lock_wait_seconds' => 0]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_an_install_sent_while_another_runs_on_the_project_is_refused_and_not_run(): void
    {
        $other = Cache::lock(WpCli::upgraderLockKey('alice'), 60);
        $this->assertTrue($other->get());

        $refused = $this->refusal(fn () => $this->plugins()->install('health-check'));

        $other->release();
        $this->assertInstanceOf(WordPressException::class, $refused);
        $this->assertSame(409, $refused->httpStatus);
        $this->assertStringContainsString('install or update is still running', $refused->getMessage());
        $this->assertSame([], $this->ran);
    }

    public function test_the_install_runs_once_the_other_has_finished_and_frees_the_project(): void
    {
        $other = Cache::lock(WpCli::upgraderLockKey('alice'), 60);
        $this->assertTrue($other->get());
        $other->release();

        $this->plugins()->install('health-check');

        $this->assertSame([['plugin', 'install', 'health-check']], $this->commands());
        $this->assertTrue(Cache::lock(WpCli::upgraderLockKey('alice'), 60)->get());
    }

    public function test_an_update_sent_while_an_install_runs_is_refused(): void
    {
        $plugins = $this->plugins();
        $second = null;
        $this->whileRunning = function () use (&$second): void {
            $this->whileRunning = null;
            $other = Cache::lock(WpCli::upgraderLockKey('alice'), 60);
            $second = $other->get() ? 'got the lock' : 'refused';
        };

        $plugins->install('akismet');

        $this->assertSame('refused', $second);
    }

    /** A theme deleted during its update: both answered success and the theme was gone. */
    public function test_a_plugin_or_theme_delete_sent_while_an_update_runs_is_refused_and_not_run(): void
    {
        $other = Cache::lock(WpCli::upgraderLockKey('alice'), 60);
        $this->assertTrue($other->get());

        $refusals = [
            $this->refusal(fn () => $this->themes()->delete('astra')),
            $this->refusal(fn () => $this->plugins()->delete('akismet')),
        ];

        $other->release();
        foreach ($refusals as $refused) {
            $this->assertInstanceOf(WordPressException::class, $refused);
            $this->assertSame(409, $refused->httpStatus);
        }
        $this->assertSame([], $this->ran);
    }

    public function test_a_delete_runs_once_the_update_has_finished(): void
    {
        $this->themes()->delete('astra');

        $this->assertSame([['theme', 'delete', 'astra']], $this->commands());
        $this->assertTrue(Cache::lock(WpCli::upgraderLockKey('alice'), 60)->get());
    }

    public function test_a_read_does_not_wait_for_a_running_install(): void
    {
        $other = Cache::lock(WpCli::upgraderLockKey('alice'), 60);
        $this->assertTrue($other->get());

        $refused = $this->refusal(fn () => $this->plugins()->isInstalled('akismet'));

        $other->release();
        $this->assertNull($refused);
        $this->assertSame([['plugin', 'is-installed', 'akismet']], $this->commands());
    }

    public function test_another_project_does_not_wait(): void
    {
        $other = Cache::lock(WpCli::upgraderLockKey('bob'), 60);
        $this->assertTrue($other->get());

        $this->plugins()->install('akismet');

        $other->release();
        $this->assertSame([['plugin', 'install', 'akismet']], $this->commands());
    }

    public function test_a_failed_install_frees_the_project(): void
    {
        $this->whileRunning = function (): void {
            throw new \RuntimeException('WP-CLI died');
        };

        $this->refusal(fn () => $this->plugins()->install('akismet'));

        $this->assertTrue(Cache::lock(WpCli::upgraderLockKey('alice'), 60)->get());
    }

    public function test_the_commands_that_run_the_upgrader(): void
    {
        foreach ([
            ['plugin', 'install', 'akismet', '--force'],
            ['plugin', 'update', 'akismet'],
            ['--skip-plugins', 'plugin', 'update', '--all'],
            ['theme', 'install', 'astra'],
            ['theme', 'update', 'astra'],
            ['core', 'update', '--version=6.7.1'],
            ['language', 'core', 'install', 'pl_PL'],
            ['language', 'plugin', 'update', '--all'],
        ] as $args) {
            $this->assertTrue(WpCli::runsUpgrader($args), implode(' ', $args));
        }
        foreach ([
            ['plugin', 'list', '--format=json'],
            ['plugin', 'delete', 'install'],
            ['plugin', 'activate', 'update'],
            ['theme', 'activate', 'astra'],
            ['core', 'version'],
            ['core', 'download', '--version=6.7.1'],
            ['core', 'update-db'],
            ['language', 'core', 'list'],
            ['user', 'update', '1'],
            [],
        ] as $args) {
            $this->assertFalse(WpCli::runsUpgrader($args), implode(' ', $args));
        }
    }

    private function refusal(callable $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    /** @return list<list<string>> the commands without the path and skip flags WpCli adds */
    private function commands(): array
    {
        return array_map(
            static fn (array $args): array => array_values(array_filter($args, static fn (string $a): bool => ! str_starts_with($a, '--'))),
            $this->ran,
        );
    }

    private function plugins(): Plugins
    {
        return new Plugins($this->cli());
    }

    private function themes(): Themes
    {
        return new Themes($this->cli());
    }

    private function cli(): WpCli
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')->andReturnUsing(function (array $args): array {
            $this->ran[] = $args;
            if ($this->whileRunning !== null) {
                ($this->whileRunning)();
            }

            return ['exit_code' => 0, 'stdout' => 'Success.', 'stderr' => ''];
        });
        $user->shouldReceive('project')->andReturn($project);
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return WpCli::for($user);
    }
}
