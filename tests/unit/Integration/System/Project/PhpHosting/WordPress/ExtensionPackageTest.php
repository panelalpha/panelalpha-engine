<?php

namespace Tests\Integration\System\Project\PhpHosting\WordPress;

use App\Exceptions\ProblemException;
use App\System\Project\PhpHosting\WordPress\ExtensionPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

/**
 * A plugin or theme ZIP is read as WordPress installs it: its one folder is the slug and its header gives the
 * version. Anything WordPress would not install is a 422 on the field the ZIP came from.
 */
class ExtensionPackageTest extends TestCase
{
    /** @var list<string> */
    private array $zips = [];

    protected function tearDown(): void
    {
        foreach ($this->zips as $zip) {
            @unlink($zip);
        }
        parent::tearDown();
    }

    public function test_a_plugin_is_its_folder_and_the_version_of_its_main_file(): void
    {
        $package = ExtensionPackage::read($this->zip([
            'my-plugin/readme.txt' => "=== My Plugin ===\nStable tag: 9.9\n",
            'my-plugin/includes/helper.php' => "<?php\n/* Plugin Name: Not the main file */",
            'my-plugin/my-plugin.php' => "<?php\n/**\n * Plugin Name: My Plugin\n * Version: 2.4.1\n */\n",
        ]), ExtensionPackage::PLUGIN, 'url');

        $this->assertSame('my-plugin', $package->slug);
        $this->assertSame('2.4.1', $package->version);
    }

    public function test_a_plugin_main_file_need_not_be_named_after_its_folder(): void
    {
        $package = ExtensionPackage::read($this->zip([
            'premium-forms/loader.php' => "<?php\n/*\nPlugin Name: Premium Forms\nVersion: 3.0.0-beta.2\n*/",
        ]), ExtensionPackage::PLUGIN, 'file');

        $this->assertSame('premium-forms', $package->slug);
        $this->assertSame('3.0.0-beta.2', $package->version);
    }

    public function test_a_theme_is_its_folder_and_the_version_in_its_style_css(): void
    {
        $package = ExtensionPackage::read($this->zip([
            'my-theme/style.css' => "/*\nTheme Name: My Theme\nVersion: 1.2\n*/\nbody{}",
            'my-theme/index.php' => '<?php',
        ]), ExtensionPackage::THEME, 'url');

        $this->assertSame('my-theme', $package->slug);
        $this->assertSame('1.2', $package->version);
    }

    public function test_a_header_without_a_version_reads_as_none(): void
    {
        $package = ExtensionPackage::read($this->zip([
            'bare/bare.php' => "<?php\n/* Plugin Name: Bare */",
        ]), ExtensionPackage::PLUGIN, 'url');

        $this->assertNull($package->version);
    }

    public function test_the_folder_macos_adds_is_not_a_second_folder(): void
    {
        $package = ExtensionPackage::read($this->zip([
            'my-plugin/my-plugin.php' => "<?php\n/* Plugin Name: My Plugin\nVersion: 1.0 */",
            '__MACOSX/my-plugin/._my-plugin.php' => 'resource fork',
        ]), ExtensionPackage::PLUGIN, 'url');

        $this->assertSame('my-plugin', $package->slug);
    }

    /** @return array<string, array{array<string, string>, string, string}> */
    public static function notPackages(): array
    {
        return [
            'files at the top, no folder' => [['my-plugin.php' => "<?php\n/* Plugin Name: Loose */"], ExtensionPackage::PLUGIN, 'must hold a single folder'],
            'two folders' => [['a/a.php' => "<?php\n/* Plugin Name: A */", 'b/b.php' => "<?php\n/* Plugin Name: B */"], ExtensionPackage::PLUGIN, 'must hold a single folder'],
            'a folder and a loose file' => [['a/a.php' => "<?php\n/* Plugin Name: A */", 'README' => 'x'], ExtensionPackage::PLUGIN, 'must hold a single folder'],
            'a plugin header only below the top of the folder' => [['p/inc/p.php' => "<?php\n/* Plugin Name: P */"], ExtensionPackage::PLUGIN, 'holds no plugin'],
            'a theme ZIP sent as a plugin' => [['t/style.css' => '/* Theme Name: T */'], ExtensionPackage::PLUGIN, 'holds no plugin'],
            'a plugin ZIP sent as a theme' => [['p/p.php' => "<?php\n/* Plugin Name: P */"], ExtensionPackage::THEME, 'holds no theme'],
            'a folder WP-CLI would read as an option' => [['-p/p.php' => "<?php\n/* Plugin Name: P */"], ExtensionPackage::PLUGIN, 'is not a plugin slug'],
        ];
    }

    /** @param  array<string, string>  $entries */
    #[DataProvider('notPackages')]
    public function test_a_zip_wordpress_would_not_install_is_a_422_on_its_field(array $entries, string $kind, string $says): void
    {
        $problem = $this->refusal(fn () => ExtensionPackage::read($this->zip($entries), $kind, 'file'));

        $this->assertSame('file', $problem['field']);
        $this->assertSame('file_not_a_package', $problem['code']);
        $this->assertStringContainsString($says, $problem['message']);
    }

    public function test_a_file_that_is_no_zip_at_all_is_a_422(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'pa-not-a-zip-');
        $this->zips[] = $file;
        file_put_contents($file, '<html>Sign in</html>');

        $problem = $this->refusal(fn () => ExtensionPackage::read($file, ExtensionPackage::PLUGIN, 'url'));

        $this->assertSame(['url', 'url_not_a_package', 'The url is not a ZIP archive.'], [$problem['field'], $problem['code'], $problem['message']]);
    }

    /** @return array<string, mixed> */
    private function refusal(callable $call): array
    {
        try {
            $call();
        } catch (ProblemException $e) {
            return $e->problems[0];
        }
        $this->fail('the package must be refused');
    }

    /** @param  array<string, string>  $entries */
    private function zip(array $entries): string
    {
        $path = sys_get_temp_dir().'/pa-package-test-'.bin2hex(random_bytes(6)).'.zip';
        $this->zips[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return $path;
    }
}
