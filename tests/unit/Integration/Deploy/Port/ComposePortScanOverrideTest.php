<?php

namespace Tests\Integration\Deploy\Port;

use App\Lib\Deploy\Port\ComposePortScan;
use PHPUnit\Framework\TestCase;

/**
 * The scan read the repository's compose file alone, while compose runs it with the overrides layered on: Postmill's
 * recipe gated its Spotlight sidecar behind a profile in the override, and the health check still probed 8969.
 */
class ComposePortScanOverrideTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pa-portscan-override-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_a_service_an_override_puts_behind_a_profile_is_not_scanned(): void
    {
        $files = [
            $this->write('docker-compose.yml', "services:\n  app:\n    image: postmill\n    ports: ['8080:80']\n"
                ."  spotlight:\n    image: ghcr.io/getsentry/spotlight\n    ports: ['8969:8969']\n"),
            $this->write('override.yml', "services:\n  spotlight:\n    profiles: ['debug']\n"),
        ];

        $this->assertSame([8080, 8969], ComposePortScan::of($files[0])['all']);
        $this->assertSame([8080], ComposePortScan::of($files)['all']);
    }

    public function test_a_port_an_override_publishes_is_scanned_with_the_base_files(): void
    {
        $files = [
            $this->write('docker-compose.yml', "services:\n  app:\n    image: app\n    ports: ['3000:3000']\n"),
            $this->write('override.yml', "services:\n  app:\n    ports: ['8080:8080']\n"),
        ];

        $scan = ComposePortScan::of($files);

        $this->assertSame([8080, 3000], $scan['all']);
        $this->assertSame(8080, $scan['primary']);
    }

    public function test_an_override_resetting_the_ports_takes_them_away(): void
    {
        $files = [
            $this->write('docker-compose.yml', "services:\n  app:\n    image: app\n    ports: ['3000:3000']\n"
                ."  admin:\n    image: admin\n    ports: ['9000:9000']\n"),
            $this->write('override.yml', "services:\n  admin:\n    ports: !reset []\n"),
        ];

        $this->assertSame([3000], ComposePortScan::of($files)['all']);
    }

    public function test_a_missing_override_leaves_the_base_files_scan(): void
    {
        $files = [
            $this->write('docker-compose.yml', "services:\n  app:\n    image: app\n    ports: ['8080:80']\n"),
            $this->dir.'/absent.yml',
        ];

        $this->assertSame(ComposePortScan::of($files[0]), ComposePortScan::of($files));
    }

    private function write(string $name, string $yaml): string
    {
        file_put_contents($this->dir.'/'.$name, $yaml);

        return $this->dir.'/'.$name;
    }
}
