<?php

namespace Tests\Integration\System\Project;

use App\System\Project\DiskUsage;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * du's total is taken when the only thing it could not do was read some folders; any other complaint fails the count.
 * The file manager's usage and the FTP accounts API both read it.
 */
class DiskUsageTest extends TestCase
{
    public function test_a_clean_run_answers_its_total(): void
    {
        $this->assertSame('42', DiskUsage::total($this->du("42\t/home/alice\n", '', 0)));
    }

    public function test_unreadable_folders_leave_the_total_short_instead_of_failing(): void
    {
        $process = $this->du(
            "42\t/home/alice\n",
            "du: cannot read directory '/home/alice/.panelalpha': Permission denied\n"
            ."du: cannot open directory '/home/alice/a': Permission denied\n"
            ."du: cannot access '/home/alice/b/c': Permission denied\n",
            1
        );

        $this->assertSame('42', DiskUsage::total($process));
    }

    public function test_another_complaint_beside_them_fails(): void
    {
        $this->expectExceptionMessage('Input/output error');

        DiskUsage::total($this->du("42\t/home/alice\n", "du: cannot read directory '/a': Permission denied\ndu: fts_read failed: Input/output error\n", 1));
    }

    public function test_an_exit_other_than_some_files_unreadable_fails(): void
    {
        $this->expectExceptionMessage('Permission denied');

        DiskUsage::total($this->du("42\t/home/alice\n", "du: cannot read directory '/a': Permission denied\n", 2));
    }

    public function test_no_total_fails(): void
    {
        $this->expectExceptionMessage('Permission denied');

        DiskUsage::total($this->du('', "du: cannot access '/home/alice': Permission denied\n", 1));
    }

    private function du(string $out, string $err, int $code): Process
    {
        $process = new Process(['sh', '-c', 'printf %s "$OUT"; printf %s "$ERR" >&2; exit "$CODE"']);
        $process->run(null, ['OUT' => $out, 'ERR' => $err, 'CODE' => (string) $code]);

        return $process;
    }
}
