<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Privileged\Root;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * LiteSpeed writes a domain's .lscache into its directory while the vhost is still loaded: one written after a deleted
 * project's home was removed made the home again, and the name was refused until root removed it.
 */
class DeletedProjectWebserverCacheTest extends TestCase
{
    private string $root;

    private string $home;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $actions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-deleted-home-cache-'.bin2hex(random_bytes(4));
        $this->home = $this->root.'/alice';
        mkdir($this->home, 0777, true);
        $this->actions = new \ArrayObject;
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_home_holding_only_its_domains_webserver_cache_is_removed(): void
    {
        mkdir($this->home.'/alice.test/.lscache/priv/a', 0777, true);
        file_put_contents($this->home.'/alice.test/.lscache/priv/a/entry', 'cached');
        mkdir($this->home.'/www.alice.test');

        $this->assertTrue($this->system()->projects()->removeHomeHoldingOnlyWebserverCache($this->home));

        $this->assertDirectoryDoesNotExist($this->home);
    }

    public function test_a_home_with_a_file_of_the_site_stays(): void
    {
        mkdir($this->home.'/alice.test/.lscache', 0777, true);
        file_put_contents($this->home.'/alice.test/index.php', '<?php');

        $this->assertFalse($this->system()->projects()->removeHomeHoldingOnlyWebserverCache($this->home));

        $this->assertFileExists($this->home.'/alice.test/index.php');
        $this->assertNotContains('files.removeTree', $this->actions->getArrayCopy());
    }

    public function test_a_file_at_the_top_of_the_home_keeps_it(): void
    {
        mkdir($this->home.'/alice.test/.lscache', 0777, true);
        file_put_contents($this->home.'/.bashrc', '');

        $this->assertFalse($this->system()->projects()->removeHomeHoldingOnlyWebserverCache($this->home));

        $this->assertDirectoryExists($this->home.'/alice.test/.lscache');
    }

    public function test_a_domain_directory_that_is_a_link_keeps_the_home(): void
    {
        mkdir($this->root.'/elsewhere/.lscache', 0777, true);
        symlink($this->root.'/elsewhere', $this->home.'/alice.test');

        $this->assertFalse($this->system()->projects()->removeHomeHoldingOnlyWebserverCache($this->home));

        $this->assertDirectoryExists($this->root.'/elsewhere/.lscache');
        $this->assertNotContains('files.removeTree', $this->actions->getArrayCopy());
    }

    /** Answers the root broker's file checks on the test's own directory. */
    private function system(): System
    {
        return new class($this->actions) extends System
        {
            /** @param \ArrayObject<int, string> $actions */
            public function __construct(private \ArrayObject $actions) {}

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = (array) $cmd;
                $action = (string) Root::askedAction($argv);
                $path = Root::askedValues($argv)[0] ?? '';
                $this->actions[] = $action;
                [$output, $ok] = match ($action) {
                    'files.isSymlink' => ['', is_link($path)],
                    'files.isDirectory' => ['', is_dir($path)],
                    'files.exists' => ['', file_exists($path) || is_link($path)],
                    'files.listAllNames' => [implode("\n", array_diff(scandir($path) ?: [], ['.', '..']))."\n", is_dir($path)],
                    'files.removeTree' => ['', $this->removeTree($path)],
                    default => ['', false],
                };
                $process = new Process(['sh', '-c', 'printf %s "$1"; exit "$2"', 'sh', $output, $ok ? '0' : '1']);
                $process->run();

                return $process;
            }

            private function removeTree(string $path): bool
            {
                exec('rm -rf -- '.escapeshellarg($path), result_code: $code);

                return $code === 0;
            }
        };
    }
}
