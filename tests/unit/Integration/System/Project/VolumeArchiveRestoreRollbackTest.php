<?php

namespace Tests\Integration\System\Project;

use App\System\Project\Dind\VolumeArchive;
use PHPUnit\Framework\TestCase;

/**
 * The restore, rollback and discard scripts of a named volume, run with sh and tar on a directory standing in for it:
 * what a restore replaced waits aside until the whole restore went through, and a restore that failed before setting
 * anything aside has nothing to roll back.
 */
class VolumeArchiveRestoreRollbackTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-vol-rollback-'.bin2hex(random_bytes(4));
        mkdir("{$this->root}/data/db", 0777, true);
        mkdir("{$this->root}/source/db", 0777, true);
        file_put_contents("{$this->root}/data/db/table.ibd", 'live rows');
        file_put_contents("{$this->root}/data/.hidden", 'live');
        file_put_contents("{$this->root}/source/db/table.ibd", 'backed up rows');
        file_put_contents("{$this->root}/source/added.txt", 'backed up');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_an_archive_that_does_not_unpack_leaves_the_volume_as_it_was_and_nothing_to_roll_back(): void
    {
        file_put_contents("{$this->root}/archive", 'not a gzip archive');
        $before = $this->volume();

        $restored = $this->runScript(VolumeArchive::volumeRestoreScript());
        $rolledBack = $this->runScript(VolumeArchive::volumeRollbackScript());

        $this->assertNotSame(0, $restored);
        $this->assertSame(0, $rolledBack);
        $this->assertSame($before, $this->volume());
    }

    public function test_a_restored_volume_keeps_what_it_replaced_aside_until_a_rollback_puts_it_back(): void
    {
        $this->pack();
        $before = $this->volume();

        $restored = $this->runScript(VolumeArchive::volumeRestoreScript());
        $afterRestore = $this->volume();
        $rolledBack = $this->runScript(VolumeArchive::volumeRollbackScript());

        $this->assertSame([0, 0], [$restored, $rolledBack]);
        $this->assertSame([
            '.panelalpha-aside/' => '',
            '.panelalpha-aside/.hidden' => 'live',
            '.panelalpha-aside/db/' => '',
            '.panelalpha-aside/db/table.ibd' => 'live rows',
            'added.txt' => 'backed up',
            'db/' => '',
            'db/table.ibd' => 'backed up rows',
        ], $afterRestore);
        $this->assertSame($before, $this->volume());
    }

    public function test_a_restore_that_went_through_discards_what_it_set_aside(): void
    {
        $this->pack();

        $restored = $this->runScript(VolumeArchive::volumeRestoreScript());
        $discarded = $this->runScript(VolumeArchive::volumeDiscardAsideScript());

        $this->assertSame([0, 0], [$restored, $discarded]);
        $this->assertSame(['added.txt' => 'backed up', 'db/' => '', 'db/table.ibd' => 'backed up rows'], $this->volume());
    }

    public function test_the_scripts_are_ash_compatible(): void
    {
        file_put_contents("{$this->root}/discard.sh", VolumeArchive::volumeDiscardAsideScript());

        exec('sh -n '.escapeshellarg("{$this->root}/discard.sh").' 2>&1', $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
    }

    private function pack(): void
    {
        exec('tar -czf '.escapeshellarg("{$this->root}/archive").' -C '.escapeshellarg("{$this->root}/source").' .', $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
    }

    private function runScript(string $script): int
    {
        file_put_contents("{$this->root}/script.sh", str_replace(['/data', '/archive'], ["{$this->root}/data", "{$this->root}/archive"], $script));
        exec('sh '.escapeshellarg("{$this->root}/script.sh").' 2>&1', $output, $exitCode);

        return $exitCode;
    }

    /** @return array<string, string> every entry of the volume, a directory with a trailing slash, => its content */
    private function volume(): array
    {
        $base = "{$this->root}/data/";
        $entries = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            $path = substr($item->getPathname(), strlen($base));
            $entries[$item->isDir() ? $path.'/' : $path] = $item->isDir() ? '' : (string) file_get_contents($item->getPathname());
        }
        ksort($entries);

        return $entries;
    }
}
