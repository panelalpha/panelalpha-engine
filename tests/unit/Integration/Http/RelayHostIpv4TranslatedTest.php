<?php

namespace Tests\Integration\Http;

use App\Rules\RelayHost;
use App\System\Services\Exim;
use Illuminate\Support\Facades\Validator;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The relay check unwrapped IPv4-mapped and NAT64 addresses but not the IPv4-translated form `::ffff:0:a.b.c.d`:
 * `::ffff:0:` with a loopback address after it passed, and Exim could not parse the dotted tail and panicked.
 */
class RelayHostIpv4TranslatedTest extends TestCase
{
    public function test_an_ipv4_translated_loopback_is_refused(): void
    {
        foreach (['::ffff:0:'.TestNetwork::LOOPBACK, '::ffff:0:7f00:1', '[::ffff:0:'.TestNetwork::LOOPBACK.']', '::ffff:0:'.TestNetwork::METADATA] as $host) {
            $this->assertNotNull(RelayHost::refusedAddressOf($host), $host);
        }
        $validator = Validator::make(['smtp_host' => '::ffff:0:'.TestNetwork::LOOPBACK], ['smtp_host' => [new RelayHost]]);
        $this->assertTrue($validator->fails());
    }

    public function test_an_ipv4_translated_public_address_reaches_exim_without_a_dotted_tail(): void
    {
        $ip = TestNetwork::public(5);
        [$a, $b, $c, $d] = array_map('intval', explode('.', $ip));
        $tail = dechex(($a << 8) | $b).'::'.dechex(($c << 8) | $d);

        $this->assertNull(RelayHost::refusedAddressOf('::ffff:0:'.$ip));
        $this->assertSame("[0::0::0::0::ffff::0::{$tail}]::25", Exim::smarthost('::ffff:0:'.$ip, '25'));
        // Unchanged for an address written in hex groups.
        $this->assertSame('[2001::db8::::25]::587', Exim::smarthost('2001:db8::25', '587'));
    }
}
