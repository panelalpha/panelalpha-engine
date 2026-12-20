<?php

namespace Tests\Integration\System\Project;

use App\System\Project\Dind\VolumeArchive;
use PHPUnit\Framework\TestCase;

/**
 * The restore, rollback and discard scripts of a named volume, run with sh and tar on a directory standing in for it:
 * what a restore replaced waits aside, in the run's own work directory, until the whole restore went through, and a
 * restore that failed before setting anything aside has nothing to roll back.
 */
class VolumeArchiveRestoreRollbackTest extends TestCase
{
    private const RUN = 'run1';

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
            '.panelalpha-restore-run1/' => '',
            '.panelalpha-restore-run1/aside/' => '',
            '.panelalpha-restore-run1/aside/.hidden' => 'live',
            '.panelalpha-restore-run1/aside/db/' => '',
            '.panelalpha-restore-run1/aside/db/table.ibd' => 'live rows',
            '.panelalpha-restore-run1/swapping' => '',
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

    /** A file name may start with a dash (any upload can make one): `mv` took it for an option and the restore and its rollback both failed. */
    public function test_a_file_whose_name_starts_with_a_dash_is_restored_and_rolled_back(): void
    {
        file_put_contents("{$this->root}/data/-evil", 'live dash');
        file_put_contents("{$this->root}/source/-n", 'backed up dash');
        $this->pack();
        $before = $this->volume();

        $restored = $this->runScript(VolumeArchive::volumeRestoreScript());
        $afterRestore = $this->volume();
        $rolledBack = $this->runScript(VolumeArchive::volumeRollbackScript());

        $this->assertSame([0, 0], [$restored, $rolledBack]);
        $this->assertSame('backed up dash', $afterRestore['-n'] ?? null);
        $this->assertSame('live dash', $afterRestore['.panelalpha-restore-run1/aside/-evil'] ?? null);
        $this->assertSame($before, $this->volume());
    }

    /**
     * A .panelalpha-aside directory the app made itself is its data: the restore went through it, it does not refuse on
     * it, and its rollback does not take it for what the restore set aside and put it over the live files.
     */
    public function test_a_panelalpha_aside_directory_the_app_made_is_restored_over_and_put_back_as_data(): void
    {
        mkdir("{$this->root}/data/.panelalpha-aside");
        file_put_contents("{$this->root}/data/.panelalpha-aside/poison.txt", 'the app\'s own');
        file_put_contents("{$this->root}/data/marker.txt", 'live');
        $this->pack();
        $before = $this->volume();

        $restored = $this->runScript(VolumeArchive::volumeRestoreScript());
        $afterRestore = $this->volume();
        $rolledBack = $this->runScript(VolumeArchive::volumeRollbackScript());

        $this->assertSame([0, 0], [$restored, $rolledBack]);
        $this->assertSame('backed up', $afterRestore['added.txt'] ?? null);
        $this->assertArrayNotHasKey('marker.txt', $afterRestore);
        $this->assertSame($before, $this->volume(), 'the live volume, the app\'s directory and marker.txt with it, is back');
    }

    /**
     * What a crashed restore left set aside is not this run's: a restore that fails before it set anything aside leaves
     * it, and the live data, exactly as they were.
     */
    public function test_a_failed_restore_never_puts_another_runs_leftover_over_the_live_data(): void
    {
        mkdir("{$this->root}/data/.panelalpha-aside");
        file_put_contents("{$this->root}/data/.panelalpha-aside/stale.txt", 'from a crashed restore');
        mkdir("{$this->root}/data/.panelalpha-restore-old/aside", 0777, true);
        file_put_contents("{$this->root}/data/.panelalpha-restore-old/aside/stale.txt", 'from a crashed restore');
        file_put_contents("{$this->root}/data/marker.txt", 'written since');
        file_put_contents("{$this->root}/archive", 'not a gzip archive');
        $before = $this->volume();

        $restored = $this->runScript(VolumeArchive::volumeRestoreScript());
        $rolledBack = $this->runScript(VolumeArchive::volumeRollbackScript());

        $this->assertNotSame(0, $restored);
        $this->assertSame(0, $rolledBack);
        $this->assertSame($before, $this->volume());
    }

    /** A restore stopped while it moved the volume's entries aside: those not moved yet are live data, and stay. */
    public function test_a_rollback_of_a_restore_stopped_while_setting_aside_keeps_the_entries_not_moved_yet(): void
    {
        mkdir("{$this->root}/data/.panelalpha-restore-run1/aside/db", 0777, true);
        mkdir("{$this->root}/data/.panelalpha-restore-run1/incoming", 0777, true);
        rename("{$this->root}/data/db/table.ibd", "{$this->root}/data/.panelalpha-restore-run1/aside/db/table.ibd");
        rmdir("{$this->root}/data/db");
        file_put_contents("{$this->root}/data/.panelalpha-restore-run1/incoming/added.txt", 'backed up');

        $rolledBack = $this->runScript(VolumeArchive::volumeRollbackScript());

        $this->assertSame(0, $rolledBack);
        $this->assertSame(['.hidden' => 'live', 'db/' => '', 'db/table.ibd' => 'live rows'], $this->volume());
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

    /** The script run as the restore runs it, with the run's work directory as $1. */
    private function runScript(string $script): int
    {
        file_put_contents("{$this->root}/script.sh", str_replace(['/data', '/archive'], ["{$this->root}/data", "{$this->root}/archive"], $script));
        exec('sh '.escapeshellarg("{$this->root}/script.sh").' '.escapeshellarg(VolumeArchive::workDir(self::RUN)).' 2>&1', $output, $exitCode);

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
