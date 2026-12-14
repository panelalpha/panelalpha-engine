<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Projects;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class ProjectDocrootRebaseTest extends TestCase
{
    public function test_a_default_docroot_follows_the_new_domain(): void
    {
        $this->assertSame(
            '/bob/public_html',
            Projects::rebasedDocumentRoot('/alice/public_html', 'alice', 'bob')
        );
    }

    public function test_a_custom_docroot_keeps_the_subpath(): void
    {
        $this->assertSame(
            '/bob/public_html/web',
            Projects::rebasedDocumentRoot('/alice/public_html/web', 'alice', 'bob')
        );
    }

    public function test_a_docroot_outside_the_source_domain_is_kept(): void
    {
        $this->assertSame(
            '/elsewhere/site',
            Projects::rebasedDocumentRoot('/elsewhere/site', 'alice', 'bob')
        );
    }

    public function test_move_account_directory_moves_a_real_directory(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice/public_html', 0777, true);

        (new Projects($this->localSystem()))->moveAccountDirectory($root . '/alice', $root . '/bob');

        $this->assertDirectoryExists($root . '/bob/public_html');
        $this->assertDirectoryDoesNotExist($root . '/alice');
    }

    public function test_move_account_directory_refuses_an_existing_destination(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice', 0777, true);
        mkdir($root . '/bob', 0777, true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Refusing to move over existing');

        (new Projects($this->localSystem()))->moveAccountDirectory($root . '/alice', $root . '/bob');
    }

    public function test_move_account_directory_refuses_a_destination_symlink(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice', 0777, true);
        mkdir($root . '/outside', 0777, true);
        symlink($root . '/outside', $root . '/bob');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Refusing to move over existing');

        (new Projects($this->localSystem()))->moveAccountDirectory($root . '/alice', $root . '/bob');
    }

    public function test_move_account_directory_refuses_a_source_symlink(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/outside', 0777, true);
        symlink($root . '/outside', $root . '/alice');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not a directory');

        (new Projects($this->localSystem()))->moveAccountDirectory($root . '/alice', $root . '/bob');
    }

    /**
     * The new domain's vhost is live while a restore moves the site's directory to its name, and LiteSpeed writes the
     * name's .lscache whenever it likes: here, between the check that the destination is free and the move.
     */
    public function test_a_move_the_webserver_cache_lands_in_front_of_is_completed(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice/public_html', 0777, true);
        file_put_contents($root . '/alice/public_html/index.php', 'site');
        $cacheWritten = false;
        $system = $this->localSystem(function (string $to) use (&$cacheWritten): void {
            if (! $cacheWritten) {
                $cacheWritten = true;
                mkdir($to . '/.lscache/a', 0777, true);
            }
        });

        (new Projects($system))->moveAccountDirectoryOverWebserverCache($root . '/alice', $root . '/bob');

        $this->assertTrue($cacheWritten, 'the cache was written in front of the first move');
        $this->assertFileExists($root . '/bob/public_html/index.php');
        $this->assertDirectoryDoesNotExist($root . '/alice');
    }

    /** A vhost render of any domain write fills the new domain's folder with its placeholder page whenever it runs. */
    public function test_a_move_the_placeholder_page_lands_in_front_of_is_completed(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice/public_html', 0777, true);
        file_put_contents($root . '/alice/public_html/index.php', 'site');
        $rendered = false;
        $system = $this->localSystem(function (string $to) use (&$rendered): void {
            if (! $rendered) {
                $rendered = true;
                mkdir($to . '/public_html', 0777, true);
                file_put_contents($to . '/public_html/index.html', 'Welcome');
            }
        });

        (new Projects($system))->moveAccountDirectoryOverWebserverCache($root . '/alice', $root . '/bob');

        $this->assertTrue($rendered, 'the placeholder was written in front of the first move');
        $this->assertSame('site', file_get_contents($root . '/bob/public_html/index.php'));
        $this->assertFileDoesNotExist($root . '/bob/public_html/index.html');
        $this->assertDirectoryDoesNotExist($root . '/alice');
    }

    public function test_a_move_over_a_destination_whose_document_root_holds_a_site_is_refused(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice', 0777, true);
        mkdir($root . '/bob/public_html', 0777, true);
        file_put_contents($root . '/bob/public_html/index.html', 'Welcome');
        file_put_contents($root . '/bob/public_html/index.php', 'someone else\'s');

        try {
            (new Projects($this->localSystem()))->moveAccountDirectoryOverWebserverCache($root . '/alice', $root . '/bob');
            $this->fail('the move went over a destination holding a site');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to move over existing', $e->getMessage());
        }

        $this->assertFileExists($root . '/bob/public_html/index.php');
    }

    public function test_a_move_over_a_destination_with_more_than_the_webserver_cache_is_refused(): void
    {
        $root = $this->tempRoot();
        mkdir($root . '/alice', 0777, true);
        mkdir($root . '/bob/.lscache', 0777, true);
        file_put_contents($root . '/bob/index.php', 'someone else\'s');

        try {
            (new Projects($this->localSystem()))->moveAccountDirectoryOverWebserverCache($root . '/alice', $root . '/bob');
            $this->fail('the move went over a destination holding files');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to move over existing', $e->getMessage());
        }

        $this->assertFileExists($root . '/bob/index.php');
        $this->assertDirectoryExists($root . '/alice');
    }

    private function tempRoot(): string
    {
        $root = sys_get_temp_dir() . '/pa-docroot-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);

        return $root;
    }

    /** @param  (callable(string): void)|null  $beforeMove  told the destination just before each mv runs */
    private function localSystem(?callable $beforeMove = null): System
    {
        return new class ($beforeMove) extends System {
            public function __construct(private $beforeMove) {}

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) && LocalRoot::isRequest($cmd) ? LocalRoot::plain($cmd) : [];
                $exit = 0;
                $output = '';

                if (($argv[0] ?? '') === 'test') {
                    $exit = match ($argv[1] ?? '') {
                        '-d' => is_dir($argv[2] ?? '') ? 0 : 1,
                        '-e' => (file_exists($argv[2] ?? '') || is_link($argv[2] ?? '')) ? 0 : 1,
                        '-L' => is_link($argv[2] ?? '') ? 0 : 1,
                        default => 1,
                    };
                } elseif (($argv[0] ?? '') === 'mv') {
                    [$from, $to] = array_slice($argv, -2);
                    if ($this->beforeMove !== null) {
                        ($this->beforeMove)($to);
                    }
                    $exit = @rename($from, $to) ? 0 : 1;
                } elseif (($argv[0] ?? '') === 'find' && in_array('-printf', $argv, true)) {
                    $dir = (string) ($argv[1] ?? '');
                    $files = [];
                    if (is_dir($dir)) {
                        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                        foreach ($walk as $file) {
                            $files[] = substr($file->getPathname(), strlen($dir) + 1);
                        }
                    }
                    $exit = is_dir($dir) ? 0 : 1;
                    $output = implode("\n", $files);
                } elseif (($argv[0] ?? '') === 'ls') {
                    $dir = (string) end($argv);
                    $names = is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : null;
                    $exit = $names === null ? 2 : 0;
                    $output = implode("\n", $names ?? []);
                } elseif (($argv[0] ?? '') === 'rm') {
                    foreach (array_slice($argv, (int) array_search('--', $argv, true) + 1) as $path) {
                        $this->removeTree($path);
                    }
                }

                return new class ($exit, $output) extends Process {
                    public function __construct(private int $code, private string $out)
                    {
                        parent::__construct(['true']);
                    }

                    public function isSuccessful(): bool
                    {
                        return $this->code === 0;
                    }

                    public function getExitCode(): ?int
                    {
                        return $this->code;
                    }

                    public function getOutput(): string
                    {
                        return $this->out;
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }
                };
            }

            private function removeTree(string $path): void
            {
                if (is_link($path) || is_file($path)) {
                    unlink($path);

                    return;
                }
                if (! is_dir($path)) {
                    return;
                }
                foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                    $this->removeTree($path . '/' . $entry);
                }
                rmdir($path);
            }
        };
    }
}
