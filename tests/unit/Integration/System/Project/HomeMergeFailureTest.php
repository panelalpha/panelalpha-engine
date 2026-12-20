<?php

namespace Tests\Integration\System\Project;

use App\System;
use App\System\Project\HomeMerge;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\TestCase;

/**
 * A restore that keeps the files there now and runs into the disk limit failed and rolled back, but stored tar's whole
 * output, over 1 MB on one line, as the task's and the backup's error. The error names the limit, and any other
 * failure keeps only the start of what the step printed.
 */
class HomeMergeFailureTest extends TestCase
{
    public function test_an_extract_the_disk_limit_stops_names_the_limit_in_one_short_sentence(): void
    {
        $tar = str_repeat("tar: ./.wp-cli/cache/core/wordpress-7.2-en_US.tar.gz: Wrote only 4608 of 10240 bytes\ntar: ./public_html: Cannot mkdir: Disk quota exceeded\n", 8000)
            ."tar: Exiting with failure status due to previous errors\n";

        $message = $this->failedMerge($tar);

        $this->assertSame(
            "Failed to extract the backup as the account: they do not fit the project's disk space or inode limit. Free some space or raise the project's limits, then restore again.",
            $message,
        );
    }

    public function test_any_other_failure_keeps_only_the_first_lines_of_its_output(): void
    {
        $lines = array_map(static fn (int $i): string => "tar: ./public_html/file{$i}: Cannot open: Permission denied", range(1, 500));

        $message = $this->failedMerge(implode("\n", $lines)."\n");

        $this->assertStringStartsWith('Failed to extract the backup as the account: tar: ./public_html/file1: Cannot open: Permission denied', $message);
        $this->assertStringContainsString('file5:', $message);
        $this->assertStringNotContainsString('file6:', $message);
        $this->assertStringEndsWith('...and 495 more line(s).', $message);
        $this->assertLessThan(1500, strlen($message));
    }

    private function failedMerge(string $stderr): string
    {
        $system = new class($stderr) extends System
        {
            public function __construct(private readonly string $stderr) {}

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return str_contains(implode(' ', (array) $cmd), 'account.extractTarFromStdin')
                    ? FakeProcess::of(2, '', $this->stderr)
                    : FakeProcess::ok();
            }
        };

        try {
            (new HomeMerge($system, '/home/alice', '1002', '1003', 60))->merge('/var/tmp/panelalpha-backup/alice/9/home.tar.gz', '/home/alice/.restore-9');
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $this->fail('the merge must fail');
    }
}
