<?php

namespace Tests\Unit\Mail;

use App\Lib\Mail\EximFailureLog;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** One Exim main log line at a time: which lines are failures, and what a failure says. */
class EximFailureLogLineTest extends TestCase
{
    private const ID = '1wSa1b-00000004Bq-7QxZ';

    /** @param  array<string, string>  $senders */
    private static function read(string $line, array &$senders = []): ?array
    {
        return EximFailureLog::read($line, $senders);
    }

    public function test_a_refused_recipient_names_the_sender_its_arrival_logged(): void
    {
        $ip = TestNetwork::public(9);
        $senders = [];

        $this->assertNull(self::read('2026-12-06 21:04:10 '.self::ID.' <= no-reply@203-0-113-5.panelalpha.direct H=(core) ['.$ip.'] P=esmtp S=1834 id=abc@panel'."\n", $senders));
        $failure = self::read('2026-12-06 21:04:11 '.self::ID.' ** nobody@example.com R=dnslookup T=remote_smtp H=mx.example.com ['.$ip.']: SMTP error from remote mail server after RCPT TO:<nobody@example.com>: 550 5.1.1 User unknown'."\n", $senders);

        $this->assertSame([
            'time' => '2026-12-06T21:04:11+00:00',
            'id' => self::ID,
            'sender' => 'no-reply@203-0-113-5.panelalpha.direct',
            'recipient' => 'nobody@example.com',
            'error' => 'SMTP error from remote mail server after RCPT TO:<nobody@example.com>: 550 5.1.1 User unknown',
            'status' => EximFailureLog::STATUS_FAILED,
        ], $failure);
    }

    public function test_an_unroutable_address_has_no_fields_before_its_error(): void
    {
        $failure = self::read('2026-12-06 21:04:11 1qWERt-0004Ab-Cd ** someone@nowhere.invalid: Unrouteable address');

        $this->assertSame('1qWERt-0004Ab-Cd', $failure['id']);
        $this->assertSame('someone@nowhere.invalid', $failure['recipient']);
        $this->assertSame('Unrouteable address', $failure['error']);
        $this->assertNull($failure['sender'], 'no arrival was read for it');
    }

    public function test_exim_giving_up_after_its_retries_is_given_up(): void
    {
        $failure = self::read('2026-12-10 03:00:00 '.self::ID.' ** late@example.com R=dnslookup T=remote_smtp: retry timeout exceeded');

        $this->assertSame(EximFailureLog::STATUS_GIVEN_UP, $failure['status']);
        $this->assertSame('retry timeout exceeded', $failure['error']);
    }

    public function test_the_sender_exim_logs_on_the_delivery_line_is_used_without_an_arrival(): void
    {
        $failure = self::read('2026-12-06 21:04:11 '.self::ID.' ** a@example.com <b@example.com> F=<app@shop.example> R=dnslookup T=remote_smtp: 550 rejected');

        $this->assertSame('a@example.com', $failure['recipient']);
        $this->assertSame('app@shop.example', $failure['sender']);
        $this->assertSame('550 rejected', $failure['error']);
    }

    public function test_a_bounce_has_the_empty_sender(): void
    {
        $senders = [];
        self::read('2026-12-06 21:04:11 '.self::ID.' <= <> R=1wSa1a-00000004Bp-6PwY U=Debian-exim P=local S=2970', $senders);

        $this->assertSame('', self::read('2026-12-06 21:04:12 '.self::ID.' ** x@example.com: Unrouteable address', $senders)['sender']);
    }

    public function test_a_completed_message_is_forgotten(): void
    {
        $senders = [];
        self::read('2026-12-06 21:04:10 '.self::ID.' <= app@shop.example P=local S=100', $senders);
        self::read('2026-12-06 21:04:12 '.self::ID.' Completed', $senders);

        $this->assertSame([], $senders);
    }

    public function test_a_time_with_a_zone_is_answered_in_utc_and_a_pid_is_skipped(): void
    {
        $failure = self::read('2026-12-06 22:04:11.123 +0100 [4711] '.self::ID.' ** x@example.com: Unrouteable address');

        $this->assertSame('2026-12-06T21:04:11+00:00', $failure['time']);
    }

    public function test_deliveries_deferrals_and_other_lines_are_not_failures(): void
    {
        foreach ([
            '2026-12-06 21:04:11 '.self::ID.' => ok@example.com R=dnslookup T=remote_smtp H=mx.example.com',
            '2026-12-06 21:04:11 '.self::ID.' => :blackhole: <no-reply@203-0-113-5.panelalpha.direct> R=panelalpha_own_sender_discard',
            '2026-12-06 21:04:11 '.self::ID.' == later@example.com R=dnslookup T=remote_smtp defer (-44): SMTP error',
            '2026-12-06 21:04:11 exim 4.98.2 daemon started: pid=7, -q30m, listening for SMTP on port 25',
            '2026-12-06 21:04:11 H=(spam) ['.TestNetwork::public(9).'] F=<x@y> rejected RCPT <z@w>: relay not permitted',
            '',
        ] as $line) {
            $this->assertNull(self::read($line), $line);
        }
    }

    public function test_nothing_of_the_message_but_the_logged_fields_is_returned(): void
    {
        $failure = self::read('2026-12-06 21:04:11 '.self::ID.' ** x@example.com: Unrouteable address');

        $this->assertSame(['time', 'id', 'sender', 'recipient', 'error', 'status'], array_keys($failure));
    }
}
