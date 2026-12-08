<?php

namespace Tests\Integration\Mail;

use App\Lib\Mail\EximFailureLog;
use PHPUnit\Framework\TestCase;

/** The failures read from the main log on the host and its rotations, as logrotate leaves them. */
class EximFailureLogFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/exim-failures-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @chmod($file, 0600);
            unlink($file);
        }
        @chmod($this->dir, 0700);
        rmdir($this->dir);
        parent::tearDown();
    }

    private static function failed(string $time, string $id, string $to): string
    {
        return "{$time} {$id} ** {$to} R=dnslookup T=remote_smtp: 550 5.1.1 User unknown\n";
    }

    private function write(string $name, string $contents, int $mtime): void
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, str_ends_with($name, '.gz') ? gzencode($contents) : $contents);
        touch($path, $mtime);
    }

    public function test_failures_across_the_rotations_come_newest_first(): void
    {
        $now = strtotime('2026-12-06 22:00:00 UTC');
        $this->write('mainlog.2.gz', "2026-12-04 10:00:00 1aaaaa-000001-AA <= app@shop.example P=local S=1\n"
            .self::failed('2026-12-04 10:00:01', '1aaaaa-000001-AA', 'one@example.com'), $now - 2 * 86400);
        $this->write('mainlog.1', self::failed('2026-12-05 10:00:00', '1bbbbb-000002-BB', 'two@example.com'), $now - 86400);
        $this->write('mainlog', "2026-12-06 21:00:00 1ccccc-000003-CC <= no-reply@x.panelalpha.direct P=esmtp S=1\n"
            ."2026-12-06 21:00:01 1ccccc-000003-CC => ok@example.com R=dnslookup T=remote_smtp\n"
            .self::failed('2026-12-06 21:00:02', '1ccccc-000003-CC', 'three@example.com')
            ."2026-12-06 21:00:03 1ccccc-000003-CC Completed\n", $now);

        $read = (new EximFailureLog($this->dir))->since($now - 7 * 86400);

        $this->assertSame(EximFailureLog::LOG_READABLE, $read['log']);
        $this->assertSame(['three@example.com', 'two@example.com', 'one@example.com'], array_column($read['failures'], 'recipient'));
        $this->assertSame('no-reply@x.panelalpha.direct', $read['failures'][0]['sender']);
        $this->assertSame('app@shop.example', $read['failures'][2]['sender'], 'the arrival is read from the compressed rotation');
    }

    public function test_since_leaves_out_older_failures_and_rotations_last_written_before_it(): void
    {
        $now = strtotime('2026-12-06 22:00:00 UTC');
        $this->write('mainlog.2.gz', 'not gzip and never opened', $now - 3 * 86400);
        $this->write('mainlog', self::failed('2026-12-06 08:00:00', '1aaaaa-000001-AA', 'early@example.com')
            .self::failed('2026-12-06 21:00:00', '1bbbbb-000002-BB', 'late@example.com'), $now);
        $log = new EximFailureLog($this->dir);

        $this->assertSame([$this->dir.'/mainlog'], $log->files(strtotime('2026-12-06 12:00:00 UTC')));
        $this->assertSame(['late@example.com'], array_column($log->since(strtotime('2026-12-06 12:00:00 UTC'))['failures'], 'recipient'));
    }

    public function test_the_limit_keeps_the_newest(): void
    {
        $now = strtotime('2026-12-06 22:00:00 UTC');
        $lines = '';
        for ($i = 0; $i < 30; $i++) {
            $lines .= self::failed(gmdate('Y-m-d H:i:s', $now - 3600 + $i), sprintf('1aaaaa-%06d-AA', $i), "r{$i}@example.com");
        }
        $this->write('mainlog', $lines, $now);

        $failures = (new EximFailureLog($this->dir))->since($now - 86400, 4)['failures'];

        $this->assertSame(['r29@example.com', 'r28@example.com', 'r27@example.com', 'r26@example.com'], array_column($failures, 'recipient'));
    }

    public function test_a_host_whose_mail_container_logs_nowhere_here_yet_says_so(): void
    {
        $read = (new EximFailureLog($this->dir))->since(0);

        $this->assertSame(['log' => EximFailureLog::LOG_MISSING, 'failures' => []], $read);
        $this->assertSame(EximFailureLog::LOG_MISSING, (new EximFailureLog($this->dir.'/none'))->state());
    }

    public function test_a_log_core_may_not_read_says_so(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every file');
        }
        $this->write('mainlog', self::failed('2026-12-06 21:00:00', '1aaaaa-000001-AA', 'x@example.com'), time());
        chmod($this->dir.'/mainlog', 0);

        $this->assertSame(['log' => EximFailureLog::LOG_UNREADABLE, 'failures' => []], (new EximFailureLog($this->dir))->since(0));
    }
}
