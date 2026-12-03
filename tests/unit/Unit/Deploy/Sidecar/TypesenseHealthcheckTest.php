<?php

namespace Tests\Unit\Deploy\Sidecar;

use App\Lib\Deploy\Compose\ComposeHarden;
use App\Lib\Deploy\Sidecar\SidecarDialects;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\TestNetwork;

/**
 * rubyevents/rubyevents deploys as a Dockerfile app with the typesense service
 * from its docker-compose.typesense.yml kept as a sidecar. That file probes
 * `curl -f http://localhost:8108/health`, and no typesense/typesense image has
 * curl (or wget): every probe was `exec: "curl": executable file not found`,
 * the sidecar went `unhealthy`, and the app, which the engine makes wait for
 * `service_healthy`, never started.
 */
class TypesenseHealthcheckTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function healthcheck(): array
    {
        return SidecarDialects::serviceOverridesFor('typesense')['healthcheck'] ?? [];
    }

    /** Exec form running bash: the images have bash, and /bin/sh (dash) has no /dev/tcp. */
    public function test_it_needs_only_bash(): void
    {
        $test = $this->healthcheck()['test'] ?? [];

        $this->assertSame(['CMD', 'bash', '-c'], array_slice($test, 0, 3));
        $this->assertStringContainsString('/dev/tcp/'.TestNetwork::LOOPBACK.'/8108', (string) ($test[3] ?? ''));
        $this->assertStringContainsString('/health', (string) ($test[3] ?? ''));
        $this->assertStringNotContainsString('curl', (string) ($test[3] ?? ''));
        $this->assertStringNotContainsString('wget', (string) ($test[3] ?? ''));
    }

    /** No `$` in it, so compose's interpolation has nothing to eat; and it survives the YAML round trip. */
    public function test_it_survives_being_written_out(): void
    {
        $command = (string) ($this->healthcheck()['test'][3] ?? '');
        $yaml = Yaml::dump(['services' => ['typesense' => ['healthcheck' => $this->healthcheck()]]], 6, 2);

        $this->assertStringNotContainsString('$', $command);
        $this->assertSame($command, Yaml::parse($yaml)['services']['typesense']['healthcheck']['test'][3]);
    }

    /** The project's curl probe is replaced on the kept sidecar, the rest of the service is left alone. */
    public function test_a_kept_typesense_gets_the_engine_healthcheck(): void
    {
        $path = sys_get_temp_dir().'/compose-typesense-'.bin2hex(random_bytes(4)).'.yaml';
        file_put_contents($path, <<<'YAML'
services:
  typesense:
    image: typesense/typesense:29.0
    container_name: rubyevents-typesense
    restart: unless-stopped
    ports:
      - "8108:8108"
    volumes:
      - typesense-data:/data
    environment:
      - TYPESENSE_DATA_DIR=/data
      - TYPESENSE_API_KEY=xyz
    command: ["--data-dir", "/data", "--api-key", "xyz", "--enable-cors", "true"]
    healthcheck:
      test: ["CMD", "curl", "-f", "http://localhost:8108/health"]
      interval: 30s
      timeout: 10s
      retries: 3
      start_period: 10s
volumes:
  typesense-data:
    driver: local
YAML
        );
        try {
            $service = ComposeHarden::extractRuntimeSidecars($path)['services']['typesense'];

            $this->assertSame($this->healthcheck(), $service['healthcheck']);
            $this->assertSame('typesense/typesense:29.0', $service['image']);
            $this->assertSame(['--data-dir', '/data', '--api-key', 'xyz', '--enable-cors', 'true'], $service['command']);
        } finally {
            unlink($path);
        }
    }
}
