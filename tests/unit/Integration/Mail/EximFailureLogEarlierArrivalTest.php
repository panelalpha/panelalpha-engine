<?php

namespace Tests\Integration\Mail;

use App\Lib\Mail\EximFailureLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** A failure lost its sender when the message arrived in a rotation last written before `since`. */
class EximFailureLogEarlierArrivalTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/exim-arrival-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function write(string $name, string $contents, string $mtime): void
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, str_ends_with($name, '.gz') ? gzencode($contents) : $contents);
        touch($path, (int) strtotime($mtime));
    }

    public function test_the_sender_is_read_from_the_rotation_before_since(): void
    {
        $this->write('mainlog.1', "2026-12-05 23:59:50 1aaaaa-000001-AA <= alice@shop.test H=(core) [".TestNetwork::public(5)."] P=esmtp S=1\n", '2026-12-06 00:00:00 UTC');
        $this->write('mainlog', "2026-12-06 00:00:30 1aaaaa-000001-AA ** bob@example.invalid R=dnslookup: Unrouteable address\n", '2026-12-06 00:05:00 UTC');
        $log = new EximFailureLog($this->dir);

        foreach (['2026-12-06 00:00:10 UTC', '2026-12-05 23:59:00 UTC'] as $since) {
            $failures = $log->since((int) strtotime($since))['failures'];
            $this->assertSame(['bob@example.invalid'], array_column($failures, 'recipient'), $since);
            $this->assertSame('alice@shop.test', $failures[0]['sender'], $since);
        }
    }

    public function test_an_arrival_some_rotations_back_is_found_and_an_older_failure_stays_out(): void
    {
        $this->write('mainlog.3.gz', "2026-12-03 09:00:00 1ccccc-000003-CC <= carol@shop.test P=local S=1\n", '2026-12-03 23:59:00 UTC');
        $this->write('mainlog.2.gz', "2026-12-04 09:00:00 1ddddd-000004-DD ** old@example.invalid: Unrouteable address\n", '2026-12-04 23:59:00 UTC');
        $this->write('mainlog.1', "2026-12-05 10:00:00 1eeeee-000005-EE <= dave@shop.test P=local S=1\n", '2026-12-05 23:59:00 UTC');
        $this->write('mainlog', "2026-12-06 10:00:00 1ccccc-000003-CC ** late@example.com R=dnslookup T=remote_smtp: retry timeout exceeded\n"
            ."2026-12-06 10:00:01 1fffff-000006-FF ** nobody@example.com: Unrouteable address\n", '2026-12-06 12:00:00 UTC');

        $failures = (new EximFailureLog($this->dir))->since((int) strtotime('2026-12-06 00:00:00 UTC'))['failures'];

        $this->assertSame(['nobody@example.com', 'late@example.com'], array_column($failures, 'recipient'));
        $this->assertNull($failures[0]['sender'], 'no arrival for it anywhere');
        $this->assertSame('carol@shop.test', $failures[1]['sender']);
    }
}
