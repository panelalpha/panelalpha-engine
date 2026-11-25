<?php

namespace Tests\Integration\Deploy\Detect;

use App\Lib\Deploy\Detect\PhpSources;
use App\Lib\Deploy\DetectProjectStrategy;
use PHPUnit\Framework\TestCase;

/**
 * PHP a project serves, as opposed to PHP a test reads: jekyll/jekyll was deployed as a PHP site because of
 * test/source/dynamic_file.php, a fixture of its own test suite.
 */
class PhpSourcesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/php-sources-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_a_fixture_in_a_test_folder_is_no_php_of_the_projects(): void
    {
        $this->write('Gemfile', "source 'https://rubygems.org'\n");
        $this->write('test/source/dynamic_file.php', "<?php echo 'fixture';\n");

        $this->assertFalse(PhpSources::present($this->dir));
        $this->assertNotSame('php', DetectProjectStrategy::detect($this->dir)['strategy']);
    }

    public function test_samples_specs_and_examples_are_not_served_either(): void
    {
        foreach (['spec/fixtures/a.php', 'samples/PHP/b.php', 'examples/c.php', 'features/bootstrap/FeatureContext.php'] as $file) {
            $this->write($file, "<?php\n");
        }

        $this->assertFalse(PhpSources::present($this->dir));
    }

    public function test_a_site_beside_its_tests_is_still_php(): void
    {
        $this->write('tests/IndexTest.php', "<?php\n");
        $this->write('public/index.php', "<?php echo 'hi';\n");

        $this->assertTrue(PhpSources::present($this->dir));
        $this->assertSame('php', DetectProjectStrategy::detect($this->dir)['strategy']);
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
