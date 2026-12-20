<?php

namespace Tests\Integration\System\Project;

use App\System;
use App\System\Project\Dind\VolumeArchive;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\Support\VolumeArchiveTimeoutFixtures;

/** A volume restore copies its archive into ~/.panelalpha-backup-scratch, which goes however the restore ends. */
class VolumeArchiveScratchTest extends TestCase
{
    use VolumeArchiveTimeoutFixtures;

    private const string SCRATCH = '/home/test/.panelalpha-backup-scratch';

    public function test_a_restore_whose_archive_does_not_unpack_leaves_no_scratch_behind(): void
    {
        $asked = [];
        $archive = new VolumeArchive($this->standInDind($this->hostWhoseTarFails($asked)));

        try {
            $archive->restoreVolume('proj_dbdata', '/tmp/volume-dbdata.tar.gz', 'run1');
            $this->fail('An archive that does not unpack fails the restore.');
        } catch (RuntimeException $e) {
            $this->assertSame('gzip: stdin: not in gzip format', $e->getMessage());
        }

        $this->assertSame([
            ['files.makeDirectories', [self::SCRATCH]],
            ['files.copy', ['/tmp/volume-dbdata.tar.gz', self::SCRATCH.'/volume-dbdata.tar.gz']],
            ['account-docker.run', 'alpine:3.20'],
            ['files.removeIfExists', [self::SCRATCH.'/volume-dbdata.tar.gz']],
            ['files.removeTree', [self::SCRATCH]],
        ], $asked);
    }

    /** A backup or a restore whose worker died never reached that cleanup; its task being retired removes the copies. */
    public function test_the_scratch_a_dead_run_left_is_removed(): void
    {
        $asked = [];

        (new VolumeArchive($this->standInDind($this->hostWhoseTarFails($asked))))->discardScratch();

        $this->assertSame([['files.removeTree', [self::SCRATCH]]], $asked);
    }

    /** @param  list<array{0: string, 1: mixed}>  $asked */
    private function hostWhoseTarFails(array &$asked): System
    {
        return new class ($asked) extends System {
            /** @param  list<array{0: string, 1: mixed}>  $asked */
            public function __construct(private array &$asked) {}

            public function engineDirPath(): string
            {
                return sys_get_temp_dir();
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $argv = (array) $cmd;
                $action = (string) LocalRoot::action($argv);
                $values = LocalRoot::values($argv);
                if ($action === 'account-docker.run') {
                    $this->asked[] = [$action, $values[1] ?? null];

                    throw new RuntimeException('gzip: stdin: not in gzip format');
                }
                $this->asked[] = [$action, $values];

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::ok();
            }
        };
    }
}
