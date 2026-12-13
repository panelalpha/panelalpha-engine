<?php

namespace Tests\Unit\System\Project\PhpHosting;

use App\System\Project\PhpHosting\PhpCli;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The boot script points /etc/alternatives/php at the selected version's CLI, so cron and shell run the site's PHP
 * rather than the image's own; this runs it against a copy of those paths.
 */
class PhpCliTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-php-cli-'.bin2hex(random_bytes(4));
        foreach (['etc/alternatives', 'usr/bin', 'usr/local/bin', 'lsws/lsphp83/bin'] as $dir) {
            mkdir("{$this->root}/{$dir}", 0777, true);
        }
        foreach (['usr/bin/php8.2', 'usr/bin/php8.3'] as $binary) {
            $this->executable($binary);
        }
        symlink("{$this->root}/usr/bin/php8.2", "{$this->root}/etc/alternatives/php");
        symlink("{$this->root}/etc/alternatives/php", "{$this->root}/usr/bin/php");
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->root]))->run();
        parent::tearDown();
    }

    public function test_php_points_at_the_selected_versions_cli(): void
    {
        $run = $this->runScript(PhpCli::script('8.3'));

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        $this->assertSame("{$this->root}/usr/bin/php8.3", readlink("{$this->root}/etc/alternatives/php"));
        // The script relinked in another process; PHP's realpath cache still holds the link from setUp().
        clearstatcache(true);
        $this->assertSame("{$this->root}/usr/bin/php8.3", realpath("{$this->root}/usr/bin/php"));
    }

    public function test_litespeeds_cli_comes_first_and_a_version_the_image_lacks_leaves_php_as_it_was(): void
    {
        $this->executable('lsws/lsphp83/bin/php');
        $this->runScript(PhpCli::script('8.3'));
        $this->assertSame("{$this->root}/lsws/lsphp83/bin/php", readlink("{$this->root}/etc/alternatives/php"));

        $run = $this->runScript(PhpCli::script('7.4'));

        $this->assertSame(0, $run->getExitCode(), 'a boot script that fails stops the boot');
        $this->assertStringContainsString('PHP 7.4 is not in this image', $run->getOutput());
        $this->assertSame("{$this->root}/lsws/lsphp83/bin/php", readlink("{$this->root}/etc/alternatives/php"));
    }

    private function runScript(string $script): Process
    {
        $process = new Process(['sh', '-c', strtr($script, [
            PhpCli::ALTERNATIVE => "{$this->root}/etc/alternatives/php",
            '/usr/local/lsws/' => "{$this->root}/lsws/",
            '/usr/local/bin/' => "{$this->root}/usr/local/bin/",
            '/usr/bin/' => "{$this->root}/usr/bin/",
        ])]);
        $process->run();

        return $process;
    }

    private function executable(string $path): void
    {
        file_put_contents("{$this->root}/{$path}", "#!/bin/sh\n");
        chmod("{$this->root}/{$path}", 0755);
    }
}
