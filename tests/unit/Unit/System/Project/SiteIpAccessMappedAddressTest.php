<?php

namespace Tests\Unit\System\Project;

use App\System\Project\SiteIpAccess;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * `allow ::ffff:a.b.c.d` was stored and written into the vhost as given, and nginx never matched an IPv4 visitor
 * against it: the owner who allowed their own address got 403. A mapped address names an IPv4 visitor and is kept as
 * that IPv4 address.
 */
class SiteIpAccessMappedAddressTest extends TestCase
{
    public function test_a_mapped_address_is_stored_as_the_ipv4_address_it_names(): void
    {
        $ip = TestNetwork::public(7);

        $this->assertSame($ip, SiteIpAccess::normalizeAddress('::ffff:'.$ip));
        $this->assertSame($ip, SiteIpAccess::normalizeAddress('::FFFF:'.$ip.'/128'));
    }

    public function test_a_range_inside_the_mapped_block_is_stored_as_the_ipv4_range(): void
    {
        $ip = TestNetwork::public(7);

        $this->assertSame(TestNetwork::prefix($ip, 24), SiteIpAccess::normalizeAddress('::ffff:'.$ip.'/120'));
        $this->assertSame(TestNetwork::ANY_CIDR, SiteIpAccess::normalizeAddress('::ffff:0:0/96'));
    }

    public function test_a_wider_ipv6_range_and_other_ipv6_addresses_stay_ipv6(): void
    {
        $this->assertSame('::/80', SiteIpAccess::normalizeAddress('::ffff:'.TestNetwork::public(7).'/80'));
        $this->assertSame('2001:db8::1', SiteIpAccess::normalizeAddress('2001:db8::1'));
        $this->assertNull(SiteIpAccess::normalizeAddress('::ffff:'.TestNetwork::public(7).'/129'));
    }
}
