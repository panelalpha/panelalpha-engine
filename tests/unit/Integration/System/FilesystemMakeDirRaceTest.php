<?php

namespace Tests\Integration\System;

use App\System;
use App\System\Filesystem;
use App\System\Privileged;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A directory another writer makes between the probe and the mkdir: a webserver switch
 * rebuilt a project while its PHP version changed, failed on "mkdir: cannot create directory './php-fpm8.3': File
 * exists", and its rollback failed on the same line.
 */
class FilesystemMakeDirRaceTest extends TestCase
{
    public function test_a_directory_made_by_another_writer_meanwhile_counts_as_made(): void
    {
        $system = $this->system(['/', '/srv', '/srv/a'], raceOn: '/srv/a/b');

        (new Filesystem($system))->makeDirWithParents('/srv/a/b', '1000:1000');

        $this->assertSame([
            Privileged::files()->makeDirectory('/srv/a/b'),
            Privileged::files()->changeOwner('1000:1000', '/srv/a/b'),
        ], $system->execs);
    }

    public function test_a_mkdir_that_fails_with_nothing_there_still_throws(): void
    {
        $system = $this->system(['/', '/srv', '/srv/a'], failOn: '/srv/a/b');

        try {
            (new Filesystem($system))->makeDirWithParents('/srv/a/b', '1000:1000');
            $this->fail('Expected makeDirWithParents() to throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        }

        $this->assertSame([Privileged::files()->makeDirectory('/srv/a/b')], $system->execs);
    }

    public function test_a_symlink_made_meanwhile_is_not_taken_for_the_directory(): void
    {
        $system = $this->system(['/', '/srv', '/srv/a'], raceOn: '/srv/a/b', raceIsSymlink: true);

        $this->expectException(\RuntimeException::class);
        (new Filesystem($system))->makeDirWithParents('/srv/a/b', '1000:1000');
    }

    /** @param list<string> $dirs */
    private function system(array $dirs, ?string $raceOn = null, ?string $failOn = null, bool $raceIsSymlink = false): System
    {
        return new class ($dirs, $raceOn, $failOn, $raceIsSymlink) extends System {
            /** @var list<array<string>|string> */
            public array $execs = [];

            /** @var list<string> */
            private array $symlinks = [];

            /** @param list<string> $dirs */
            public function __construct(private array $dirs, private ?string $raceOn, private ?string $failOn, private bool $raceIsSymlink)
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $path = (string) end($cmd);
                $exists = $cmd === Privileged::files()->isSymlink($path)
                    ? in_array($path, $this->symlinks, true)
                    : in_array($path, $this->dirs, true);

                return new class ($exists ? 0 : 1) extends Process {
                    public function __construct(private int $fakeExitCode)
                    {
                        parent::__construct(['true']);
                    }

                    public function getExitCode(): ?int
                    {
                        return $this->fakeExitCode;
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->execs[] = $cmd;
                $path = is_array($cmd) ? (string) end($cmd) : '';
                if ($cmd === Privileged::files()->makeDirectory($path) && $path === $this->raceOn) {
                    // Another writer made it just before this mkdir.
                    $this->dirs[] = $path;
                    if ($this->raceIsSymlink) {
                        $this->symlinks[] = $path;
                    }
                    throw new \RuntimeException("mkdir: cannot create directory './".basename($path)."': File exists");
                }
                if ($cmd === Privileged::files()->makeDirectory($path) && $path === $this->failOn) {
                    throw new \RuntimeException("mkdir: cannot create directory './".basename($path)."': Permission denied");
                }

                return '';
            }
        };
    }
}
