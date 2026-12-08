<?php

namespace Tests\Unit\Support;

use App\Support\ProcessPool;
use PHPUnit\Framework\TestCase;

/** Commands run at most N at a time, each handed back whole as it finishes. */
class ProcessPoolTest extends TestCase
{
    /** @return list<string> a PHP one-liner that marks its start and end in $dir, sleeping in between */
    private function command(string $dir, string $name, float $seconds, int $exit = 0): array
    {
        $code = sprintf(
            'file_put_contents(%1$s."/".%2$s.".start", (string) microtime(true)); echo "line one of ", %2$s, "\n"; '
            .'usleep(%3$d); fwrite(STDERR, "warning of ".%2$s."\n"); echo "line two of ", %2$s, "\n"; '
            .'file_put_contents(%1$s."/".%2$s.".end", (string) microtime(true)); exit(%4$d);',
            var_export($dir, true), var_export($name, true), (int) ($seconds * 1_000_000), $exit,
        );

        return [PHP_BINARY, '-r', $code];
    }

    public function test_at_most_n_run_at_a_time_and_each_comes_back_whole(): void
    {
        $dir = sys_get_temp_dir().'/process-pool-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $finished = [];

        (new ProcessPool())->run([
            'a' => $this->command($dir, 'a', 2.0),
            'b' => $this->command($dir, 'b', 0.2, 3),
            'c' => $this->command($dir, 'c', 0.2),
        ], 2, function (string $key, int $code, string $output, float $seconds) use (&$finished): void {
            $finished[] = [$key, $code, $output, $seconds];
        });

        $this->assertSame(['b', 'c', 'a'], array_column($finished, 0), 'in the order they finish');
        $this->assertSame([3, 0, 0], array_column($finished, 1));
        $this->assertSame("line one of b\nline two of b\nwarning of b\n", $finished[0][2]);
        $at = static fn (string $file): float => (float) file_get_contents("{$dir}/{$file}");
        $this->assertGreaterThanOrEqual($at('b.end'), $at('c.start'), 'the third starts only when one of the first two is done');
        $this->assertLessThan($at('a.end'), $at('b.start'), 'the first two run side by side');
        $this->assertGreaterThan(1.9, $finished[2][3]);

        array_map('unlink', glob("{$dir}/*") ?: []);
        rmdir($dir);
    }

    public function test_nothing_to_run_returns_at_once(): void
    {
        $called = false;
        (new ProcessPool())->run([], 4, function () use (&$called): void {
            $called = true;
        });

        $this->assertFalse($called);
    }
}
