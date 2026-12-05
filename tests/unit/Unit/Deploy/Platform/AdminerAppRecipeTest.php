<?php

namespace Tests\Unit\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformRegistry;
use App\Lib\Deploy\Platform\PlatformStage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * vrana/adminer has no entry point in the repository: the recipe's build compiles one into public/, the document root, where it is the only file. compile.php names its output
 * after Adminer\VERSION, adminer.php on a -dev version and adminer-<version>.php on a release commit, which is where
 * the default branch sits right after a release. A build that only knew adminer.php failed there, the deploy fell
 * back to the plain PHP recipe, and the site answered 403.
 */
class AdminerAppRecipeTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/adminer-recipe-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->dir.'/public/*') ?: []), ...(glob($this->dir.'/*') ?: [])] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_a_release_commit_compiles_to_the_entry_point(): void
    {
        $this->fakeCompile('6.3.2');

        $this->assertTrue($this->build()->isSuccessful());

        $this->assertSame("<?php // adminer 6.3.2\n", file_get_contents($this->dir.'/public/index.php'));
        $this->assertFileDoesNotExist($this->dir.'/adminer-6.3.2.php');
    }

    public function test_a_dev_version_compiles_to_the_entry_point(): void
    {
        $this->fakeCompile('6.3.3-dev');

        $this->assertTrue($this->build()->isSuccessful());

        $this->assertSame("<?php // adminer 6.3.3-dev\n", file_get_contents($this->dir.'/public/index.php'));
        $this->assertFileDoesNotExist($this->dir.'/adminer.php');
    }

    public function test_a_compile_that_writes_nothing_fails_the_build(): void
    {
        file_put_contents($this->dir.'/compile.php', "<?php echo \"nothing\\n\";\n");

        $this->assertFalse($this->build()->isSuccessful());
        $this->assertFileDoesNotExist($this->dir.'/public/index.php');
    }

    /**
     * The repository root holds compile.php, which writes files when it runs, lang.php and the whole source: the
     * document root is a directory the build fills with the compiled entry point and nothing else.
     */
    public function test_only_the_compiled_entry_point_is_published(): void
    {
        $this->fakeCompile('6.3.2');
        $this->assertTrue($this->build()->isSuccessful());

        $manifest = PlatformRegistry::find('adminer');
        $this->assertNotNull($manifest);
        $this->assertSame('php', $manifest->strategy);
        $this->assertSame('public', $manifest->docroot);
        $served = array_values(array_diff(scandir($this->dir.'/'.$manifest->docroot) ?: [], ['.', '..']));
        $this->assertSame(['index.php'], $served);
        $this->assertFileExists($this->dir.'/compile.php', 'left where it is, outside the document root');
        $this->assertFileDoesNotExist($this->dir.'/index.php');
    }

    /** compile.php as Adminer writes it: the version picks the name. */
    private function fakeCompile(string $version): void
    {
        file_put_contents($this->dir.'/compile.php', <<<PHP
            <?php
            \$version = '{$version}';
            \$filename = 'adminer' . (preg_match('~-dev\$~', \$version) ? '' : '-' . \$version) . '.php';
            file_put_contents(\$filename, "<?php // adminer {\$version}\\n");
            echo "\$filename created.\\n";
            PHP);
        file_put_contents($this->dir.'/lang.php', "<?php\n");
    }

    private function build(): Process
    {
        $manifest = PlatformRegistry::find('adminer');
        $this->assertNotNull($manifest);
        $commands = $manifest->stage(PlatformStage::BUILD);
        $this->assertCount(1, $commands);

        $process = new Process(['sh', '-c', $commands[0]->run], $this->dir);
        $process->run();

        return $process;
    }
}
