<?php

namespace Tests\Integration\Deploy\Port;

use App\Lib\Deploy\Port\ComposePortScan;
use App\Lib\Deploy\Port\PortMapping;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A port outside 1-65535 publishes nothing: Docker refuses the mapping, so `65536:80` never becomes the project's app
 * port.
 */
class ComposePortRangeTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pa-port-range-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function compose(string $yaml): string
    {
        $path = $this->dir . '/compose.yaml';
        file_put_contents($path, $yaml);

        return $path;
    }

    public function test_a_stack_that_publishes_only_out_of_range_ports_offers_none(): void
    {
        // A compose file as uploaded.
        $path = $this->compose(<<<'YAML'
        services:
          web:
            image: nginx:alpine
            ports:
              - "0:80"
              - "-1:80"
              - "65536:80"
        YAML);

        $this->assertSame(['all' => [], 'refused' => []], ComposePortScan::of($path));
        $this->assertSame(8080, ComposePortScan::primaryOf($path));
    }

    public function test_an_out_of_range_port_beside_a_valid_one_is_not_chosen(): void
    {
        $path = $this->compose(<<<'YAML'
        services:
          web:
            image: acme/app
            ports:
              - "65536:80"
              - "9000:9000"
              - target: 80
                published: 70000
              - "8081:65536"
        YAML);

        $this->assertSame(['all' => [9000], 'primary' => 9000, 'refused' => []], ComposePortScan::of($path));
    }

    public function test_every_entry_form_outside_the_range_is_no_mapping(): void
    {
        foreach (['65536:80', TestNetwork::ANY.':65536:80', '8080:65536', '65536', '99999/tcp', 65536, 0, -1] as $entry) {
            $this->assertNull(PortMapping::parse($entry), var_export($entry, true));
        }
        foreach ([['target' => 80, 'published' => 65536], ['target' => 65536], ['target' => 80, 'published' => '65536']] as $entry) {
            $this->assertNull(PortMapping::parse($entry), json_encode($entry));
        }
    }

    public function test_the_ends_of_the_range_are_still_ports(): void
    {
        $this->assertSame([65535, 80], self::ends(PortMapping::parse('65535:80')));
        $this->assertSame([1, 65535], self::ends(PortMapping::parse('1:65535')));
        $this->assertSame([65535, null], self::ends(PortMapping::parse(65535)));
        $this->assertSame([8080, 80], self::ends(PortMapping::parse(['target' => 80, 'published' => '8080'])));
    }

    /** @return array{int, ?int} */
    private static function ends(?PortMapping $mapping): array
    {
        self::assertNotNull($mapping);

        return [$mapping->hostPort, $mapping->containerPort];
    }
}
