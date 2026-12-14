<?php

namespace Tests\Integration\System\Services;

use App\System;
use App\System\Services\Exim;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** The test address is written into the To: header; a line break there adds headers. */
class EximTestEmailTest extends TestCase
{
    public function test_an_address_with_a_header_injection_is_refused_before_anything_runs(): void
    {
        $system = new class extends System {
            public int $runs = 0;

            public function __construct()
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->runs++;

                return Process::fromShellCommandline('true');
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        try {
            (new Exim($system))->sendTestEmail("a@example.com\nBcc: victim@example.org\n\nspam");
        } finally {
            $this->assertSame(0, $system->runs);
        }
    }

    public function test_a_deferred_message_is_not_reported_as_sent(): void
    {
        $mx = TestNetwork::public(5);
        $output = <<<EXIM
            LOG: MAIN
              <= root@mail U=root P=local S=361
            delivering 1uPq3x-000012-2b
            Connecting to mx.example.org [{$mx}]:25 ...  failed: Connection refused
            LOG: MAIN
              == user@example.org R=dnslookup T=remote_smtp defer (111): Connection refused
            EXIM;

        $this->assertSame([
            'status' => 'deferred',
            'delivered' => false,
            'reason' => 'R=dnslookup T=remote_smtp defer (111): Connection refused',
        ], Exim::deliveryOutcome($output, 0));
    }

    public function test_delivery_and_bounce_are_told_apart(): void
    {
        $delivered = "LOG: MAIN\n  <= root@mail U=root P=local S=361\n"
            . "  SMTP<< 250 2.0.0 Ok: queued as 4ABC\n"
            . "LOG: MAIN\n  => user@example.org R=dnslookup T=remote_smtp H=mx.example.org [".TestNetwork::public(5)."] C=\"250 2.0.0 Ok\"\n"
            . "LOG: MAIN\n  Completed\n";
        $this->assertSame('delivered', Exim::deliveryOutcome($delivered, 0)['status']);
        $this->assertTrue(Exim::deliveryOutcome($delivered, 0)['delivered']);

        $bounced = "LOG: MAIN\n  ** user@example.test: Unrouteable address\n";
        $this->assertSame(
            ['status' => 'failed', 'delivered' => false, 'reason' => 'Unrouteable address'],
            Exim::deliveryOutcome($bounced, 0)
        );

        // A timestamped log line reads the same.
        $this->assertSame('deferred', Exim::deliveryOutcome('2026-09-30 10:00:00 1uPq3x-000012-2b == u@example.org R=x defer (-53): retry time not reached', 0)['status']);

        $this->assertSame('not_sent', Exim::deliveryOutcome('service "mail" is not running', 1)['status']);
        $this->assertSame('unknown', Exim::deliveryOutcome('', 0)['status']);
    }

    /** Exim logs a discard as a delivery to `:blackhole:`; the router the engine writes for its own name discards. */
    public function test_a_message_a_router_discards_is_not_reported_as_delivered(): void
    {
        $output = "LOG: MAIN\n  <= root@mail U=root P=local S=361\n"
            . "R: panelalpha_own_sender_discard for ops@198-51-100-10.panelalpha.direct\n"
            . "LOG: MAIN\n  => :blackhole: <ops@198-51-100-10.panelalpha.direct> R=panelalpha_own_sender_discard\n"
            . "LOG: MAIN\n  Completed\n";

        $this->assertSame([
            'status' => 'discarded',
            'delivered' => false,
            'reason' => ':blackhole: <ops@198-51-100-10.panelalpha.direct> R=panelalpha_own_sender_discard',
        ], Exim::deliveryOutcome($output, 0));
        $this->assertSame(
            'discarded',
            Exim::deliveryOutcome('2026-12-13 18:10:00 1xco7F-000000006z4-3Bhc => :blackhole: <a@example.org> R=x', 0)['status'],
            'a timestamped log line reads the same'
        );
    }

    public function test_a_delivery_next_to_a_discard_is_still_a_delivery(): void
    {
        $output = "  => :blackhole: <a@example.org> R=x\n"
            . "  => b@example.org R=dnslookup T=remote_smtp H=mx.example.org [".TestNetwork::public(5)."] C=\"250 2.0.0 Ok\"\n";

        $this->assertSame(['status' => 'delivered', 'delivered' => true, 'reason' => null], Exim::deliveryOutcome($output, 0));
    }

    public function test_the_result_carries_the_outcome_next_to_the_raw_output(): void
    {
        $system = new class extends System {
            public function __construct()
            {
            }

            public function composeFilePath(): string
            {
                return '/dev/null';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(['sh', '-c', 'echo "LOG: MAIN" >&2; echo "  == a@example.org R=dnslookup T=remote_smtp defer (111): Connection refused" >&2']);
                $process->run();

                return $process;
            }
        };

        $result = (new Exim($system))->sendTestEmail('a@example.org');

        $this->assertSame(0, $result['exit_code']);
        $this->assertSame('deferred', $result['status']);
        $this->assertFalse($result['delivered']);
        $this->assertStringContainsString('Connection refused', $result['stderr']);
    }

    /** The message and its sender are the broker's, so only the address travels in the request. */
    public function test_the_test_email_asks_only_for_the_address(): void
    {
        $system = new class extends System {
            /** @var list<string> */
            public array $cmd = [];

            public function __construct()
            {
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->cmd = (array) $cmd;
                $process = Process::fromShellCommandline('true');
                $process->run();

                return $process;
            }
        };

        (new Exim($system))->sendTestEmail('a@example.org');

        $this->assertSame(['a@example.org'], array_slice($system->cmd, -1));
        $this->assertStringNotContainsString('userdomain.com', implode(' ', $system->cmd));
    }

    /**
     * The test answered with the first line of whatever listened on the relay's port: an SSH or database banner of a host
     * the engine reaches. Only an SMTP reply is quoted.
     */
    public function test_a_peer_that_is_not_an_smtp_server_is_not_quoted(): void
    {
        $peer = TestNetwork::PRIVATE_10;
        $banner = 'SSH-2.0-OpenSSH_9.6p1 Ubuntu-3ubuntu13.20';
        $stderr = "  SMTP<< {$banner}\n  SMTP(close)>>\n"
            ."LOG: MAIN\n  == a@example.org R=smarthost T=remote_smtp_smarthost defer (-19) H={$peer} [{$peer}]: Malformed SMTP reply in response to initial connection: {$banner}\n";
        $system = new class ($stderr) extends System {
            public function __construct(private string $stderr)
            {
            }

            public function composeFilePath(): string
            {
                return '/dev/null';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(['sh', '-c', 'printf "%s" "$0" >&2; echo "  SMTP<< 220 relay.example.org ESMTP"', $this->stderr]);
                $process->run();

                return $process;
            }
        };

        $result = (new Exim($system))->sendTestEmail('a@example.org');

        $this->assertSame('deferred', $result['status']);
        $this->assertStringNotContainsString('OpenSSH', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Malformed SMTP reply in response to initial connection', (string) $result['reason']);
        $this->assertStringContainsString('SMTP<< 220 relay.example.org ESMTP', $result['stdout']);
    }
}
