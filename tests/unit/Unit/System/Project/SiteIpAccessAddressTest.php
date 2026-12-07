<?php

namespace Tests\Unit\System\Project;

use App\System\Project\SiteIpAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** The addresses an IP access rule takes, in the one spelling nginx is given and duplicates are found by. */
class SiteIpAccessAddressTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function accepted(): array
    {
        return [
            'an IPv4 address' => [TestNetwork::public(7), TestNetwork::public(7)],
            'surrounding spaces' => [' '.TestNetwork::public(7).' ', TestNetwork::public(7)],
            'an IPv4 range' => [TestNetwork::prefix(TestNetwork::public(7), 24), TestNetwork::prefix(TestNetwork::public(7), 24)],
            'host bits of a range are cleared' => [TestNetwork::public(77).'/24', TestNetwork::prefix(TestNetwork::public(77), 24)],
            'an odd prefix' => [TestNetwork::private(5).'/12', TestNetwork::prefix(TestNetwork::private(5), 12)],
            'a full IPv4 prefix is the address' => [TestNetwork::public(7).'/32', TestNetwork::public(7)],
            'every IPv4 address' => [TestNetwork::public2(1).'/0', TestNetwork::ANY_CIDR],
            'an IPv6 address in its short form' => ['2001:0db8:0000:0000:0000:0000:0000:0001', '2001:db8::1'],
            'an IPv6 range' => ['2001:db8:abcd:12::1/48', '2001:db8:abcd::/48'],
            'a full IPv6 prefix is the address' => ['2001:db8::1/128', '2001:db8::1'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_an_address_is_stored_in_its_canonical_form(string $given, string $stored): void
    {
        $this->assertSame($stored, SiteIpAccess::normalizeAddress($given));
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'empty' => [''],
            'a hostname' => ['example.com'],
            'all' => ['all'],
            'a short IPv4' => ['10.1'],
            'an octet too large' => ['256.1.1.1'],
            'an IPv4 prefix too long' => [TestNetwork::private(1).'/33'],
            'an IPv6 prefix too long' => ['2001:db8::/129'],
            'a negative prefix' => [TestNetwork::private(1).'/-1'],
            'an empty prefix' => [TestNetwork::private(1).'/'],
            'a netmask' => [TestNetwork::private(1).'/'.TestNetwork::MASK_24],
            'a zone id' => ['fe80::1%eth0'],
            'an nginx directive smuggled in' => [TestNetwork::private(1).'; allow all'],
        ];
    }

    #[DataProvider('refused')]
    public function test_anything_else_is_refused(string $given): void
    {
        $this->assertNull(SiteIpAccess::normalizeAddress($given));
    }
}
