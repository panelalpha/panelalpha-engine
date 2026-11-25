<?php

namespace Tests\Unit\Deploy\Port;

use App\Lib\Deploy\Port\ComposePortScan;
use App\Lib\Deploy\Port\PortMapping;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** A UDP port never serves HTTP, so it is neither probed nor routed to. */
class ComposePortScanUdpTest extends TestCase
{
    public function test_a_udp_port_beside_web_ports_is_not_offered(): void
    {
        $scan = ComposePortScan::ofParsed(['services' => [
            'web' => ['image' => 'nginx', 'ports' => ['8080:80']],
            'echo' => ['image' => 'alpine/socat', 'expose' => ['3000']],
            'uecho' => ['image' => 'alpine/socat', 'expose' => ['4000/udp']],
        ]]);

        $this->assertNotContains(4000, $scan['all']);
        $this->assertContains(8080, $scan['all']);
        $this->assertContains(3000, $scan['all']);
    }

    public function test_a_compose_file_whose_only_ports_are_udp_offers_none(): void
    {
        $scan = ComposePortScan::ofParsed(['services' => ['dns' => ['image' => 'coredns/coredns', 'ports' => [
            '5353:53/udp',
            ['target' => 5354, 'published' => 5354, 'protocol' => 'udp'],
        ]]]]);

        $this->assertSame([], $scan['all']);
        $this->assertArrayNotHasKey('primary', $scan);
    }

    public function test_only_an_entry_naming_another_protocol_is_not_tcp(): void
    {
        $this->assertTrue(PortMapping::isTcp(8080));
        $this->assertTrue(PortMapping::isTcp('8080:80'));
        $this->assertTrue(PortMapping::isTcp('8080:80/TCP'));
        $this->assertTrue(PortMapping::isTcp(['target' => 80, 'protocol' => 'tcp']));
        $this->assertTrue(PortMapping::isTcp(['target' => 80]));
        $this->assertFalse(PortMapping::isTcp('4000/udp'));
        $this->assertFalse(PortMapping::isTcp(TestNetwork::LOOPBACK.':53:53/udp'));
        $this->assertFalse(PortMapping::isTcp(['target' => 53, 'protocol' => 'UDP']));
    }
}
