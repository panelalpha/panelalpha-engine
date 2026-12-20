<?php

namespace Tests\Unit\System\Project\PhpHosting\WordPress;

use App\Models\Domain;
use App\Models\User;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\Exception as WordPressException;
use App\System\Project\PhpHosting\WordPress\Plugins;
use App\System\Project\PhpHosting\WordPress\QuotaExceeded;
use App\System\Project\PhpHosting\WordPress\Themes;
use App\System\Project\PhpHosting\WordPress\WpCli;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * A plugin or theme install or update from wordpress.org that fails, such as one the disk or inode quota cut short,
 * empties WP-CLI's package cache, so a truncated archive in it does not fail every later install of the slug. A
 * failure the quota caused is reported as the project's limit, not in WP-CLI's words.
 */
class ExtensionDownloadCacheTest extends TestCase
{
    private const QUOTA = 'Error: Download failed. Disk quota exceeded';

    /** @var list<list<string>> */
    private array $calls = [];

    private bool $clearFails = false;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_failed_plugin_install_empties_the_cache_and_names_the_limit(): void
    {
        $this->assertFailure(fn () => $this->plugins(1)->install('akismet'));

        $this->assertSame([['plugin', 'install', 'akismet'], ['cli', 'cache', 'clear']], $this->commands());
    }

    public function test_a_failed_plugin_update_empties_the_cache_and_keeps_its_reason(): void
    {
        $this->assertFailure(fn () => $this->plugins(1)->update('akismet'));

        $this->assertContains(['cli', 'cache', 'clear'], $this->commands());
    }

    public function test_a_failed_theme_install_or_update_empties_the_cache_and_keeps_its_reason(): void
    {
        $this->assertFailure(fn () => $this->themes(1)->install('astra'));
        $this->assertSame([['theme', 'install', 'astra'], ['cli', 'cache', 'clear']], $this->commands());

        $this->calls = [];
        $this->assertFailure(fn () => $this->themes(1)->update('astra'));
        $this->assertContains(['cli', 'cache', 'clear'], $this->commands());
    }

    public function test_a_cache_that_cannot_be_emptied_leaves_the_install_failure_to_report(): void
    {
        $this->clearFails = true;

        $this->assertFailure(fn () => $this->plugins(1)->install('akismet'));
    }

    public function test_an_install_that_succeeds_or_comes_from_a_staged_zip_leaves_the_cache(): void
    {
        $this->plugins(0)->install('akismet');
        $this->themes(0)->update('astra');
        $this->assertFailure(fn () => $this->plugins(1)->install('/home/alice/.panelalpha/package.zip', force: true));

        $this->assertNotContains(['cli', 'cache', 'clear'], $this->commands());
    }

    private function assertFailure(callable $change): void
    {
        try {
            $change();
            $this->fail('the failed WP-CLI change must throw');
        } catch (WordPressException $e) {
            $this->assertInstanceOf(QuotaExceeded::class, $e);
            $this->assertSame(QuotaExceeded::MESSAGE, $e->getMessage());
            $this->assertSame(422, $e->httpStatus);
        }
    }

    /** @return list<list<string>> each call without its options */
    private function commands(): array
    {
        return array_map(
            static fn (array $args): array => array_values(array_filter($args, static fn (string $arg): bool => ! str_starts_with($arg, '-'))),
            array_values(array_filter($this->calls, static fn (array $args): bool => ! in_array($args[0], ['maintenance-mode', 'eval'], true))),
        );
    }

    private function plugins(int $exitCode): Plugins
    {
        return new Plugins(WpCli::for($this->user($exitCode)));
    }

    private function themes(int $exitCode): Themes
    {
        return new Themes(WpCli::for($this->user($exitCode)));
    }

    /** A project whose installs and updates exit with $exitCode, maintenance mode off and no must-use plugin. */
    private function user(int $exitCode): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->username = 'alice';
        $project = Mockery::mock(Project::class);
        $project->shouldReceive('homeDirPath')->andReturn('/home/alice');
        $project->shouldReceive('resolvePath')
            ->andReturnUsing(fn (string $path): string => (new FileManager($project))->resolvePath($path));
        $project->shouldReceive('runWpCli')
            ->andReturnUsing(function (array $args) use ($exitCode): array {
                $this->calls[] = $args;

                return match (true) {
                    $args[0] === 'maintenance-mode' => ['exit_code' => 1, 'stdout' => '', 'stderr' => ''],
                    $args[0] === 'cli' && $this->clearFails => throw new \RuntimeException('the cache cannot be read'),
                    $args[0] === 'cli', $args[0] === 'eval' => ['exit_code' => 0, 'stdout' => '', 'stderr' => ''],
                    $args[1] === 'list' => ['exit_code' => 0, 'stdout' => '[]', 'stderr' => ''],
                    $exitCode === 0 => ['exit_code' => 0, 'stdout' => "Success: done.\n", 'stderr' => ''],
                    default => ['exit_code' => $exitCode, 'stdout' => '', 'stderr' => self::QUOTA."\n"],
                };
            });
        $user->shouldReceive('project')->andReturn($project);
        $domain = Mockery::mock(Domain::class);
        $domain->shouldReceive('getDocumentRoot')->andReturn('/example.test/public_html');
        $user->shouldReceive('getMainDomain')->andReturn($domain);

        return $user;
    }
}
