<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\System\Project\PhpHosting\PhpRuntime;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The script that unpacks the core archive WP-CLI downloaded, run with the system's sh and tar on an archive written
 * as wordpress.org writes it: pax headers carry the paths longer than 100 characters, which PharData cut short.
 */
class CoreArchiveUnpackTest extends TestCase
{
    /** 124 characters below the install directory, longer than the 100 a plain tar header holds with wordpress/. */
    private const LONG = 'wp-includes/php-ai-client/src/Providers/Contracts/Operations/Handlers/ProviderWithOperationsHandlerInterfaceForLongNames.php';

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if ((new Process(['find', '/dev/null', '-maxdepth', '0', '-newermt', '@0']))->run() !== 0) {
            $this->markTestSkipped('needs GNU find, as the account containers ship: this find has no -newermt');
        }
        $this->dir = sys_get_temp_dir().'/pa-core-unpack-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/build/wordpress/'.dirname(self::LONG), 0700, true);
        mkdir($this->dir.'/site', 0700);
        file_put_contents($this->dir.'/build/wordpress/'.self::LONG, '<?php interface Long {}');
        file_put_contents($this->dir.'/build/wordpress/index.php', '<?php // index');
        (new Process(['tar', '--format=pax', '-czf', $this->dir.'/wordpress.tar.gz', '-C', $this->dir.'/build', 'wordpress']))->mustRun();
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
        parent::tearDown();
    }

    public function test_the_archive_wp_cli_left_is_unpacked_whole_into_the_install_directory_and_removed(): void
    {
        $since = time() - 1;
        copy($this->dir.'/wordpress.tar.gz', $this->dir.'/site/wp_6b2463a1d53d8.tar.gz');
        file_put_contents($this->dir.'/site/notes.txt', 'the customer\'s own');

        $run = $this->unpack($since);

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertSame('<?php interface Long {}', file_get_contents($this->dir.'/site/'.self::LONG), 'the full name, not one cut at 100 characters');
        $this->assertFileExists($this->dir.'/site/index.php');
        $this->assertFileDoesNotExist($this->dir.'/site/wp_6b2463a1d53d8.tar.gz');
        $this->assertSame('the customer\'s own', file_get_contents($this->dir.'/site/notes.txt'));
    }

    public function test_the_archive_from_wp_clis_cache_is_unpacked_the_same_way(): void
    {
        $since = time() - 1;
        copy($this->dir.'/wordpress.tar.gz', $this->dir.'/site/wordpress-7.2-en_US.tar.gz');

        $run = $this->unpack($since);

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertFileExists($this->dir.'/site/'.self::LONG);
        $this->assertFileDoesNotExist($this->dir.'/site/wordpress-7.2-en_US.tar.gz');
    }

    public function test_an_archive_that_was_there_before_the_download_is_not_unpacked(): void
    {
        copy($this->dir.'/wordpress.tar.gz', $this->dir.'/site/wordpress-6.0-en_US.tar.gz');
        touch($this->dir.'/site/wordpress-6.0-en_US.tar.gz', time() - 3600);

        $run = $this->unpack(time() - 60);

        $this->assertSame(1, $run->getExitCode());
        $this->assertStringContainsString('WP-CLI left no WordPress archive in', $run->getErrorOutput());
        $this->assertFileExists($this->dir.'/site/wordpress-6.0-en_US.tar.gz');
        $this->assertFileDoesNotExist($this->dir.'/site/index.php');
    }

    private function unpack(int $since): Process
    {
        $run = new Process(['sh', '-c', PhpRuntime::UNPACK_SCRIPT, 'unpack', $this->dir.'/site', (string) $since]);
        $run->run();

        return $run;
    }
}
