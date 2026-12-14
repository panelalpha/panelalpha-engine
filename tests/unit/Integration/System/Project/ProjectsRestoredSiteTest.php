<?php

namespace Tests\Integration\System\Project;

use App\Lib\Project\ClassicAppType;
use App\Models\Domain as DomainModel;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\FileManager;
use App\System\Project\PhpHosting\WordPress\SiteCopy;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Projects;
use App\System\Services\Mysql\DatabaseCopyResult;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\FakeWordPressSite;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A PHP hosting backup restored into a new project: its main-domain folder and document root move under the new
 * domain, and the WordPress among its files is found in the copy itself and pointed at the databases restored for it.
 */
class ProjectsRestoredSiteTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    /** @var list<array{string, string|null}> project and install directory the copy's WordPress was read at */
    private array $pointed = [];

    /** @var list<string> */
    private array $removed = [];

    private ?FakeWordPressSite $site = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-restored-site-'.bin2hex(random_bytes(6));
        $this->app->instance(ClassicAppType::class, new ClassicAppType(static fn (array $argv): string => ''));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        Mockery::close();
        parent::tearDown();
    }

    public function test_the_restored_wordpress_moves_under_the_new_domain_and_is_pointed_at_its_own_database(): void
    {
        [$source, $copy] = $this->restoredPair(null);

        $this->projects()->serveRestoredSite($source, $copy, $this->databases());

        $this->assertDirectoryExists($this->root.'/copy/copy.test/public_html/wp-includes');
        $this->assertDirectoryDoesNotExist($this->root.'/copy/shop.example');
        $this->assertSame('/copy.test/public_html', $copy->fresh()?->getMainDomain()?->getDocumentRoot());
        $this->assertSame([['copy', $this->root.'/copy/copy.test/public_html']], $this->pointed);
        $this->assertSame('copy_wp', $this->site?->constants['DB_NAME']);
        $this->assertSame('copy_wpuser', $this->site?->constants['DB_USER']);
        $this->assertSame('copy-secret', $this->site?->constants['DB_PASSWORD']);
        $this->assertSame('https://copy.test', $this->site?->options['home']);
        $this->assertSame('https://copy.test', $this->site?->options['siteurl']);
    }

    /** The source's record of its install is followed under the copy's home, wherever below the folder it is. */
    public function test_a_subdirectory_install_the_source_recorded_is_found_in_the_copy_and_recorded_for_it(): void
    {
        [$source, $copy] = $this->restoredPair('public_html/blog');

        $this->projects()->serveRestoredSite($source, $copy, $this->databases());

        $this->assertSame([['copy', $this->root.'/copy/copy.test/public_html/blog']], $this->pointed);
        $this->assertSame($this->root.'/copy/copy.test/public_html/blog', User::findByUsernameOrFail('copy')->app_path);
    }

    /** A drop-in naming the source's folders reaches nothing the copy can see; one that names none reaches its own cache. */
    public function test_a_cache_drop_in_naming_the_source_s_home_is_removed_and_another_kept(): void
    {
        [$source, $copy] = $this->restoredPair(null);
        $content = $this->root.'/copy/shop.example/public_html/wp-content';
        mkdir($content, 0777, true);
        file_put_contents($content.'/advanced-cache.php', "<?php include '{$this->root}/source/shop.example/public_html/wp-content/plugins/cache/phase1.php';");
        file_put_contents($content.'/object-cache.php', "<?php \$redis = new Redis(); \$redis->connect('localhost');");

        $this->projects()->serveRestoredSite($source, $copy, $this->databases());

        $this->assertSame([$this->root.'/copy/copy.test/public_html/wp-content/advanced-cache.php'], $this->removed);
        $this->assertFileExists($this->root.'/copy/copy.test/public_html/wp-content/object-cache.php');
    }

    public function test_a_restored_site_without_wordpress_only_moves_under_the_new_domain(): void
    {
        [$source, $copy] = $this->restoredPair(null, wordPress: false);

        $this->projects()->serveRestoredSite($source, $copy, $this->databases());

        $this->assertFileExists($this->root.'/copy/copy.test/public_html/index.php');
        $this->assertSame('/copy.test/public_html', $copy->fresh()?->getMainDomain()?->getDocumentRoot());
        $this->assertSame([], $this->pointed);
    }

    /**
     * A vhost render for another project's domain write fills the new project's domain folder with its placeholder page
     * while the restore runs: the restored site takes its place.
     */
    public function test_the_placeholder_page_the_new_domain_got_meanwhile_is_replaced_by_the_restored_site(): void
    {
        [$source, $copy] = $this->restoredPair(null, wordPress: false);
        mkdir($this->root.'/copy/copy.test/public_html', 0777, true);
        mkdir($this->root.'/copy/copy.test/.lscache');
        file_put_contents($this->root.'/copy/copy.test/public_html/index.html', 'Welcome');

        $this->projects()->serveRestoredSite($source, $copy, $this->databases());

        $this->assertFileExists($this->root.'/copy/copy.test/public_html/index.php');
        $this->assertFileDoesNotExist($this->root.'/copy/copy.test/public_html/index.html');
        $this->assertDirectoryDoesNotExist($this->root.'/copy/shop.example');
        $this->assertSame('/copy.test/public_html', $copy->fresh()?->getMainDomain()?->getDocumentRoot());
    }

    /** Nothing would serve the copy left under the source's name, and it would fill the new project's disk. */
    public function test_a_restored_site_that_cannot_take_the_new_domain_is_not_left_under_the_source_s_name(): void
    {
        [$source, $copy] = $this->restoredPair(null, wordPress: false);
        mkdir($this->root.'/copy/copy.test/public_html', 0777, true);
        file_put_contents($this->root.'/copy/copy.test/public_html/index.php', 'already there');

        try {
            $this->projects()->serveRestoredSite($source, $copy, $this->databases());
            $this->fail('the restore moved over a folder holding a site');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to move over existing', $e->getMessage());
        }

        $this->assertSame('already there', file_get_contents($this->root.'/copy/copy.test/public_html/index.php'));
        $this->assertDirectoryDoesNotExist($this->root.'/copy/shop.example');
    }

    /** Without the restored database and login WordPress would keep signing in to the source's. */
    public function test_a_wordpress_on_a_database_the_backup_did_not_hold_fails(): void
    {
        [$source, $copy] = $this->restoredPair(null);

        $this->expectExceptionMessage("WordPress uses database 'source_wp' as 'source_wpuser', which the project does not own");

        $this->projects()->serveRestoredSite($source, $copy, new DatabaseCopyResult);
    }

    private function databases(): DatabaseCopyResult
    {
        return new DatabaseCopyResult(
            ['source_wp' => 'copy_wp'],
            ['source_wpuser' => 'copy_wpuser'],
            ['copy_wpuser' => 'copy-secret'],
        );
    }

    /**
     * The source's WordPress at the subdirectory given or the document root, recorded when in a subdirectory, and the
     * copy's home as the backup restored it: the source's folders, under the source's domain.
     *
     * @return array{0: User, 1: User}
     */
    private function restoredPair(?string $install, bool $wordPress = true): array
    {
        $source = $this->makeUser('source', ['mysql_prefix' => 'source_'], 'shop.example');
        $this->makeMainDomain($source, 'shop.example');
        $source->app_path = $install === null ? null : $this->root.'/source/shop.example/'.$install;
        $source->save();

        $copy = $this->makeUser('copy', ['mysql_prefix' => 'copy_'], 'copy.test');
        $this->makeMainDomain($copy, 'copy.test');

        $dir = $this->root.'/copy/shop.example/'.($install ?? 'public_html');
        mkdir($dir, 0777, true);
        if (! $wordPress) {
            file_put_contents($dir.'/index.php', '<?php');

            return [$source, $copy];
        }
        mkdir($dir.'/wp-includes');
        file_put_contents($dir.'/wp-includes/version.php', '<?php');
        file_put_contents($dir.'/wp-config.php', '<?php');

        return [$source, $copy];
    }

    private function projects(): Projects
    {
        $siteCopy = new SiteCopy(function (User $user, ?string $path = null): WordPress {
            $this->pointed[] = [$user->username, $path];
            $this->site = new FakeWordPressSite(
                ['DB_NAME' => 'source_wp', 'DB_USER' => 'source_wpuser', 'DB_PASSWORD' => 'source-secret'],
                ['home' => 'https://shop.example', 'siteurl' => 'https://shop.example', 'blog_public' => '1'],
                home: $this->root.'/'.$user->username,
            );

            return $this->site->wordPress($path);
        });

        return new class($this->system(), $siteCopy) extends Projects
        {
            public function __construct(System $system, private SiteCopy $fakeSiteCopy)
            {
                parent::__construct($system);
            }

            protected function siteCopy(): SiteCopy
            {
                return $this->fakeSiteCopy;
            }
        };
    }

    /** Root work on the test's own directories: the checks read them, a rename moves, a removal unlinks. */
    private function system(): System
    {
        $removed = &$this->removed;

        return new class($this->root, $removed) extends System
        {
            /** @param list<string> $removed */
            public function __construct(private string $root, private array &$removed) {}

            public function project(User $model): Project
            {
                $removed = &$this->removed;

                return new class($this, $this->root.'/'.$model->username, $removed) extends Project
                {
                    /** @param list<string> $removed */
                    public function __construct(private System $host, private string $home, private array &$removed) {}

                    public function homeDirPath(): string
                    {
                        return $this->home;
                    }

                    public function fixPermissions(): void {}

                    public function fileManager(): FileManager
                    {
                        $removed = &$this->removed;

                        return new class($removed) extends FileManager
                        {
                            /** @param list<string> $removed */
                            public function __construct(private array &$removed) {}

                            public function remove(string $path, bool $recursive = false): void
                            {
                                $this->removed[] = $path;
                                unlink($path);
                            }
                        };
                    }
                };
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function fileExists(string $path): bool
                    {
                        return is_file($path);
                    }

                    public function isSymlink(string $path): bool
                    {
                        return is_link($path);
                    }

                    public function fileGetContents(string $path): string
                    {
                        return (string) file_get_contents($path);
                    }
                };
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                $paths = LocalRoot::isRequest($argv) ? LocalRoot::values($argv) : [];
                match (LocalRoot::action($argv)) {
                    'files.rename' => rename((string) $paths[0], (string) $paths[1]),
                    'files.removeTree' => array_map(static fn (mixed $path) => exec('rm -rf '.escapeshellarg((string) $path)), $paths),
                    default => null,
                };
                if (LocalRoot::action($argv) === 'files.isSymlink') {
                    return is_link((string) $paths[0]) ? FakeProcess::ok() : FakeProcess::failed();
                }
                if (LocalRoot::action($argv) === 'files.listAllNames') {
                    return FakeProcess::ok(implode("\n", array_diff(scandir((string) $paths[0]) ?: [], ['.', '..'])));
                }
                if (LocalRoot::action($argv) === 'files.relativeFilePaths') {
                    return FakeProcess::ok(self::relativeFiles((string) $paths[0]));
                }

                return FakeProcess::forCommand($argv);
            }

            private static function relativeFiles(string $dir): string
            {
                $files = [];
                $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($walk as $file) {
                    $files[] = substr($file->getPathname(), strlen($dir) + 1);
                }

                return implode("\n", $files);
            }
        };
    }
}
