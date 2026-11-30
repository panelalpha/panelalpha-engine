<?php

namespace Tests\Integration\WordpressMigration;

use App\System\Project\PhpHosting\WordPress\Migration\Steps\InstallDestinationPluginStep;
use App\System\Project\PhpHosting\WordPress\Migration\Steps\InstallSourcePluginStep;
use App\System\Project\PhpHosting\WordPress\Migration\WordpressMigratorZip;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\TestNetwork;
use ZipArchive;

/**
 * Release zip or tag-archive fixture → install zip with panelalpha-migrator/ root, no network.
 * Only the release pinned by its SHA-256 is repacked.
 */
class WordpressMigratorZipTest extends WordpressMigrationTestCase
{
    public function test_repack_puts_plugin_under_panelalpha_migrator_and_excludes_branding(): void
    {
        $fixture = $this->buildTagArchiveFixture([
            'panelalpha-migrator.php' => "<?php\n// plugin\n",
            'uninstall.php' => "<?php\n// uninstall\n",
            'branding.php' => "<?php\n// must not ship\n",
            'assets/logo.png' => 'fake-png',
        ]);

        $installZip = null;
        try {
            $installZip = (new WordpressMigratorZip)->repackFromTagArchive($fixture);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($installZip) === true);

            $this->assertNotFalse($zip->locateName('panelalpha-migrator/panelalpha-migrator.php'));
            $this->assertNotFalse($zip->locateName('panelalpha-migrator/uninstall.php'));
            $this->assertFalse($zip->locateName('panelalpha-migrator/branding.php'));
            $this->assertFalse($zip->locateName('branding.php'));
            $this->assertNotFalse($zip->locateName('panelalpha-migrator/assets/logo.png'));

            // Tag wrapper directory must not appear at the install zip root.
            $this->assertFalse($zip->locateName('panelalpha-migrator-1.2.2/panelalpha-migrator.php'));

            $zip->close();
        } finally {
            @unlink($fixture);
            if (is_string($installZip) && is_file($installZip)) {
                $workDir = dirname($installZip);
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($workDir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                );
                /** @var \SplFileInfo $file */
                foreach ($iterator as $file) {
                    if ($file->isDir()) {
                        @rmdir($file->getPathname());
                    } else {
                        @unlink($file->getPathname());
                    }
                }
                @rmdir($workDir);
            }
        }
    }

    public function test_a_flat_release_zip_is_repacked_under_panelalpha_migrator(): void
    {
        $this->fakeRelease();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->download()) === true);
        $this->assertNotFalse($zip->locateName('panelalpha-migrator/panelalpha-migrator.php'));
        $this->assertFalse($zip->locateName('panelalpha-migrator.php'));
        $zip->close();
    }

    public function test_discard_removes_the_migrator_temp_directory(): void
    {
        $workDir = sys_get_temp_dir().'/wp-migrator-'.bin2hex(random_bytes(4));
        mkdir($workDir, 0700, true);
        $zipPath = $workDir.'/panelalpha-migrator-install.zip';
        file_put_contents($zipPath, 'zip');

        $cache = new \ReflectionProperty(WordpressMigratorZip::class, 'cache');
        $cache->setValue(null, [41 => $zipPath]);

        WordpressMigratorZip::discard(41);

        $this->assertDirectoryDoesNotExist($workDir);
        $this->assertSame([], $cache->getValue(null));
    }

    public function test_repack_rejects_parent_directory_entry(): void
    {
        $tmp = sys_get_temp_dir().'/wp-migrator-slip-'.bin2hex(random_bytes(4));
        mkdir($tmp, 0700, true);
        $this->registerFixtureCleanup($tmp);

        $zipPath = $tmp.'/tag.zip';
        $escaped = $tmp.'/work/escaped.php';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('../escaped.php', '<?php echo "nope";');
        $zip->close();

        try {
            (new WordpressMigratorZip)->repackFromTagArchive($zipPath, $tmp.'/work');
            $this->fail('Expected RuntimeException for a parent-directory zip entry');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('unsafe path', $e->getMessage());
            $this->assertFileDoesNotExist($escaped);
        }
    }

    public function test_repack_fails_when_panelalpha_migrator_php_missing(): void
    {
        $fixture = $this->buildTagArchiveFixture([
            'wordpress-migrator.php' => "<?php\n// the retired plugin\n",
            'uninstall.php' => "<?php\n",
        ]);

        try {
            (new WordpressMigratorZip)->repackFromTagArchive($fixture);
            $this->fail('Expected RuntimeException for missing panelalpha-migrator.php');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('panelalpha-migrator.php', $e->getMessage());
        } finally {
            @unlink($fixture);
        }
    }

    public function test_the_default_release_is_v1_2_2_pinned_by_its_checksum(): void
    {
        $this->assertSame('1.2.2', config('services.wordpress_migrator.version'));
        $this->assertSame(
            'https://github.com/panelalpha/panelalpha-migrator/releases/download/v1.2.2/panelalpha-migrator.zip',
            config('services.wordpress_migrator.release_url'),
        );
        $this->assertSame(
            '8d010832277aaae317234ff25900fcfa53ef38a030716700c2628d3a93bf4a93',
            config('services.wordpress_migrator.sha256'),
        );
    }

    public function test_a_release_that_is_not_the_pinned_one_is_refused_and_leaves_nothing_behind(): void
    {
        $this->fakeRelease();
        config(['services.wordpress_migrator.sha256' => str_repeat('0', 64)]);
        $before = $this->migratorWorkDirs();

        try {
            $this->download();
            $this->fail('A release whose SHA-256 is not the pinned one was repacked');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not the pinned one', $e->getMessage());
            $this->assertStringContainsString('WORDPRESS_MIGRATOR_SHA256', $e->getMessage());
        }

        $this->assertSame($before, $this->migratorWorkDirs());
    }

    public function test_the_pinned_checksum_is_compared_without_regard_to_case(): void
    {
        $this->fakeRelease();
        config(['services.wordpress_migrator.sha256' => strtoupper((string) config('services.wordpress_migrator.sha256'))]);

        $this->assertFileExists($this->download());
    }

    public function test_the_import_jobs_download_waits_as_long_as_any_bounded_download(): void
    {
        $seconds = new \ReflectionProperty(WordpressMigratorZip::class, 'downloadSeconds');
        $stepZip = static fn (object $step): WordpressMigratorZip => (new \ReflectionProperty($step, 'zip'))->getValue($step);

        $this->assertSame(600, $seconds->getValue(new WordpressMigratorZip));
        $this->assertSame(WordpressMigratorZip::JOB_DOWNLOAD_SECONDS, $seconds->getValue($stepZip(new InstallDestinationPluginStep)));
        $this->assertSame(WordpressMigratorZip::JOB_DOWNLOAD_SECONDS, $seconds->getValue($stepZip(new InstallSourcePluginStep)));
    }

    public function test_download_failure_raises_clear_error(): void
    {
        try {
            (new WordpressMigratorZip)->downloadAndRepack('http://'.TestNetwork::LOOPBACK.':1/does-not-exist.zip');
            $this->fail('Expected RuntimeException for failed download');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('download', strtolower($e->getMessage()));
        }
    }

    private function download(): string
    {
        $installZip = (new WordpressMigratorZip)->downloadAndRepack('https://releases.example/panelalpha-migrator.zip');
        $this->registerFixtureCleanup(dirname($installZip));

        return $installZip;
    }

    /** The release zip as GitHub serves it: the plugin's files with no wrapper directory. */
    private function fakeRelease(): void
    {
        $archive = $this->buildTagArchiveFixture([
            'panelalpha-migrator.php' => "<?php\n/**\n * Plugin Name: PanelAlpha Migrator\n * Version: 1.2.2\n */\n",
            'uninstall.php' => "<?php\n",
        ], wrapper: null);
        $body = (string) file_get_contents($archive);
        config(['services.wordpress_migrator.sha256' => hash('sha256', $body)]);
        Http::fake(['releases.example/*' => Http::response($body)]);
    }

    /**
     * @return list<string>
     */
    private function migratorWorkDirs(): array
    {
        $dirs = glob(sys_get_temp_dir().'/wp-migrator-*', GLOB_ONLYDIR) ?: [];
        sort($dirs);

        return $dirs;
    }

    /**
     * @param  array<string, string>  $files  relative path => contents under the tag top dir
     * @param  ?string  $wrapper  the archive's top directory; null for a flat archive
     */
    private function buildTagArchiveFixture(array $files, ?string $wrapper = 'panelalpha-migrator-1.2.2'): string
    {
        $tmp = sys_get_temp_dir().'/wp-migrator-fixture-'.bin2hex(random_bytes(6));
        mkdir($tmp, 0700, true);
        $top = $tmp.'/tree';
        mkdir($top, 0700, true);

        foreach ($files as $relative => $contents) {
            $path = $top.'/'.$relative;
            $dir = dirname($path);
            if (! is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($path, $contents);
        }

        $zipPath = $tmp.'/tag.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($top, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = ($wrapper === null ? '' : $wrapper.'/')
                .substr($file->getPathname(), strlen($top) + 1);
            $relative = str_replace('\\', '/', $relative);
            if ($file->isDir()) {
                $zip->addEmptyDir(rtrim($relative, '/').'/');
            } else {
                $zip->addFile($file->getPathname(), $relative);
            }
        }
        $zip->close();

        // Leave extracted tree; only the zip path is returned. Clean later.
        $this->registerFixtureCleanup($tmp);

        return $zipPath;
    }

    /** @var list<string> */
    private array $fixtureDirs = [];

    private function registerFixtureCleanup(string $dir): void
    {
        $this->fixtureDirs[] = $dir;
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtureDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getPathname());
                } else {
                    @unlink($file->getPathname());
                }
            }
            @rmdir($dir);
        }
        $this->fixtureDirs = [];
        parent::tearDown();
    }
}
