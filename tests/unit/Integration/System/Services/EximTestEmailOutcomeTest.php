<?php

namespace Tests\Integration\System\Services;

use App\System\Services\Exim;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/** What the test e-mail reports, read from the lines `exim -v` printed (recorded from Exim 4.98.2). */
class EximTestEmailOutcomeTest extends TestCase
{
    /** STARTTLS failed on the certificate and Exim delivered in plain text: the delivery line alone looks clean. */
    public function test_a_delivery_after_a_failed_starttls_is_not_reported_as_a_clean_delivery(): void
    {
        $relay = TestNetwork::PRIVATE_10;
        $output = "LOG: MAIN\n  <= <> U=root P=local S=412\n"
            ."  SMTP>> STARTTLS\n  SMTP<< 220 go\n  SMTP(close)>>\n"
            ."LOG: MAIN\n  TLS session: (certificate verification failed): certificate invalid: delivering unencrypted to H={$relay} [{$relay}] (not in hosts_require_tls)\n"
            ."Connecting to {$relay} [{$relay}]:2581 ...\n"
            ."LOG: MAIN\n  => a@example.invalid R=smarthost T=remote_smtp_smarthost H={$relay} [{$relay}] C=\"250 OK queued\"\n"
            ."LOG: MAIN\n  Completed\n";

        $outcome = Exim::deliveryOutcome($output, 0);

        $this->assertSame('delivered_unencrypted', $outcome['status']);
        $this->assertTrue($outcome['delivered']);
        $this->assertSame("TLS session: (certificate verification failed): certificate invalid: delivering unencrypted to H={$relay} [{$relay}] (not in hosts_require_tls)", $outcome['reason']);
    }

    /**
     * Gmail and SendGrid answer a wrong login with 535 and close the connection when Exim tries its next authenticator:
     * the deferral names only the closed connection, which read like a network problem.
     */
    public function test_a_refused_login_is_a_failure_with_the_relays_answer(): void
    {
        $relay = TestNetwork::PRIVATE_10;
        $output = "LOG: MAIN\n  <= <> U=root P=local S=412\n"
            ."  SMTP>> AUTH PLAIN AHUAc2VjcmV0\n  SMTP<< 535-5.7.8 Username and Password not accepted\n         535 5.7.8 bye\n"
            ."LOG: MAIN\n  plain authenticator failed H=smtp.example.net [{$relay}] 535-5.7.8 Username and Password not accepted\n535 5.7.8 bye\n"
            ."  SMTP>> AUTH LOGIN\n  SMTP(close)>>\n"
            ."LOG: MAIN\n  == a@example.invalid R=smarthost T=remote_smtp_smarthost defer (-18) H=smtp.example.net [{$relay}]: Remote host closed connection in response to AUTH LOGIN\n";

        $outcome = Exim::deliveryOutcome($output, 0);

        $this->assertSame('failed', $outcome['status']);
        $this->assertFalse($outcome['delivered']);
        $this->assertSame("plain authenticator failed H=smtp.example.net [{$relay}] 535-5.7.8 Username and Password not accepted", $outcome['reason']);
    }

    /** A relay that took the message without the login it refused still delivered it; a temporary refusal stays a deferral. */
    public function test_a_delivery_or_a_temporary_refusal_is_not_turned_into_a_failure(): void
    {
        $relay = TestNetwork::PRIVATE_10;
        $refused = "LOG: MAIN\n  plain authenticator failed H=smtp.example.net [{$relay}] 535-5.7.8 Username and Password not accepted\n";
        $delivered = $refused."LOG: MAIN\n  => a@example.invalid R=smarthost T=remote_smtp_smarthost H=smtp.example.net [{$relay}] C=\"250 OK\"\n";
        $this->assertSame('delivered', Exim::deliveryOutcome($delivered, 0)['status']);

        $temporary = "LOG: MAIN\n  plain authenticator failed H=smtp.example.net [{$relay}] 454 4.7.0 Temporary authentication failure\n"
            ."LOG: MAIN\n  == a@example.invalid R=smarthost T=remote_smtp_smarthost defer (-18) H=smtp.example.net [{$relay}]: Remote host closed connection in response to AUTH LOGIN\n";
        $this->assertSame('deferred', Exim::deliveryOutcome($temporary, 0)['status']);
    }
}
