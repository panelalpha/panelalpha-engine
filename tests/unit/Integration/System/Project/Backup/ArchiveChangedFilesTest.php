<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\User;
use App\Support\JobDeadline;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Backup\AccountConfig;
use App\System\Project\Backup\HomeFiles;
use App\System\Project\Backup\ProjectFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\HostCommand;
use Tests\Support\LocalRoot;

/**
 * A live site writes into its home while a backup archives it. GNU tar then exits 1 ("some files differ") with the
 * archive written; only an exit of 2 or more, or a 1 that tar did not give, is a failed archive.
 */
class ArchiveChangedFilesTest extends TestCase
{
    private const string CHANGED = 'tar: ./alice.example/public_html/loadtest: file changed as we read it';

    private const string REMOVED = 'tar: ./alice.example/public_html/wp-content/cache/page.html: File removed before we read it';

    public function test_files_changed_while_tar_read_the_home_are_warnings_and_the_archive_stands(): void
    {
        $system = $this->system(1, self::CHANGED."\n".self::REMOVED."\n");

        $warnings = $this->homeFiles($system)->archive('/tmp/home.tar.gz');

        $this->assertSame([self::CHANGED, self::REMOVED], $warnings);
        $this->assertSame(['tar'], $system->ran, 'one archive request, run once');
    }

    public function test_a_project_and_its_config_archive_warn_the_same_way(): void
    {
        $system = $this->system(1, self::CHANGED."\n");
        $project = $this->project($system);

        $this->assertSame([self::CHANGED], (new ProjectFiles($project, JobDeadline::startingNow()))->archive('/tmp/files.tar.gz'));
        $this->assertSame([self::CHANGED], (new AccountConfig($project, JobDeadline::startingNow()))->archive('/tmp/panelalpha.tar.gz'));
    }

    public function test_a_clean_archive_warns_about_nothing(): void
    {
        $this->assertSame([], $this->homeFiles($this->system(0, ''))->archive('/tmp/home.tar.gz'));
    }

    public function test_a_tar_error_still_fails_the_archive(): void
    {
        $system = $this->system(2, "tar: ./alice.example/private: Cannot open: Permission denied\ntar: Exiting with failure status due to previous errors\n");

        $this->expectExceptionMessage('Cannot open: Permission denied');

        $this->homeFiles($system)->archive('/tmp/home.tar.gz');
    }

    public function test_exit_1_from_a_wrapper_that_never_ran_tar_fails_the_archive(): void
    {
        $system = $this->system(1, "ionice: ioprio_set failed: Operation not permitted\n");

        $this->expectExceptionMessage('ioprio_set failed');

        $this->homeFiles($system)->archive('/tmp/home.tar.gz');
    }

    public function test_exit_1_with_nothing_said_fails_the_archive(): void
    {
        $this->expectException(\Exception::class);

        $this->homeFiles($this->system(1, ''))->archive('/tmp/home.tar.gz');
    }

    private function system(int $exitCode, string $stderr): System
    {
        $system = new class () extends System {
            /** @var list<string> the program each broker request ran */
            public array $ran = [];

            public int $exitCode = 0;

            public string $stderr = '';

            public function engineDirPath(): string
            {
                return sys_get_temp_dir();
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) && LocalRoot::isRequest($cmd) ? (array) HostCommand::argv($cmd) : [];
                if (! in_array('tar', $argv, true)) {
                    return self::finished(0, '');
                }
                $this->ran[] = 'tar';

                return self::finished($this->exitCode, $this->stderr);
            }

            private static function finished(int $exitCode, string $stderr): Process
            {
                $process = new Process(['sh', '-c', 'printf "%s" "$1" >&2; exit "$2"', 'sh', $stderr, (string) $exitCode]);
                $process->run();

                return $process;
            }
        };
        $system->exitCode = $exitCode;
        $system->stderr = $stderr;

        return $system;
    }

    private function homeFiles(System $system): HomeFiles
    {
        return new HomeFiles($this->project($system), JobDeadline::startingNow());
    }

    private function project(System $system): ProjectAggregate
    {
        $user = new User();
        $user->username = 'alice';

        return new ProjectAggregate($system, $user);
    }
}
