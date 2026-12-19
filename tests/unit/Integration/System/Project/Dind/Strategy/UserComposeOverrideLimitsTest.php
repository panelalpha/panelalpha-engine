<?php

namespace Tests\Integration\System\Project\Dind\Strategy;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\ServiceLimits;
use App\Lib\Host\HostCpus;
use App\System\Project\Dind\Strategy\UserComposeStrategy;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * A plain `docker-compose.override.yml` replaced the run file's memory held to the account, its 30 s stop grace and
 * `unless-stopped` in Compose's merge, and a service only the override defined started with none of the defaults.
 */
class UserComposeOverrideLimitsTest extends TestCase
{
    use StrategyHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHarness();
        HostCpus::fake(4);
    }

    protected function tearDown(): void
    {
        HostCpus::fake(null);
        $this->tearDownHarness();
        parent::tearDown();
    }

    public function test_the_layered_override_keeps_the_run_files_bounds_and_defaults_the_service_it_adds(): void
    {
        $this->putFile('docker-compose.yml', "services:\n  app:\n    image: nginx:1.27\n    ports:\n      - \"8080:80\"\n");
        $this->putFile('docker-compose.override.yml', <<<'YAML'
            services:
              app:
                cpus: 8
                mem_limit: 1500m
                stop_grace_period: 1h
                restart: always
              extra:
                image: alpine:3.20
                command: [sleep, "120"]
            YAML);

        $this->strategy()->refreshRunFile($this->dir, '1001:1001');

        $services = $this->layeredOverride()['services'];
        $this->assertLessThan(1500, ServiceLimits::toMegabytes($services['app']['mem_limit']));
        $this->assertSame('4', (string) $services['app']['cpus']);
        $this->assertSame('30s', $services['app']['stop_grace_period']);
        $this->assertSame('unless-stopped', $services['app']['restart']);
        $this->assertArrayHasKey('mem_limit', $services['extra']);
        $this->assertSame('0.75', (string) $services['extra']['cpus']);
        $this->assertSame(1024, $services['extra']['pids_limit']);
        $this->assertSame('json-file', $services['extra']['logging']['driver']);
    }

    public function test_an_override_that_only_sets_the_environment_is_layered_as_written(): void
    {
        $this->putFile('docker-compose.yml', "services:\n  app:\n    image: nginx:1.27\n    ports:\n      - \"8080:80\"\n");
        $this->putFile('docker-compose.override.yml', "services:\n  app:\n    environment:\n      MODE: x\n");

        $this->strategy()->refreshRunFile($this->dir, '1001:1001');

        $this->assertSame(['services' => ['app' => ['environment' => ['MODE' => 'x']]]], $this->layeredOverride());
    }

    private function strategy(): UserComposeStrategy
    {
        return new UserComposeStrategy($this->harnessDind(
            ['UID' => 1001, 'GID' => 1001, 'memory_limit' => 1024],
            null,
            null,
            null,
            null,
            'https://acme.example.test',
            $this->dir.'/docker-compose.yml'
        ));
    }

    /** @return array<string, mixed> the override copy the run layers, as it was written */
    private function layeredOverride(): array
    {
        $prefix = "write {$this->dir}/".EngineArtifacts::RUN_CLIENT_OVERRIDE;
        $writes = array_values(array_filter(
            $this->events,
            static fn (string $event): bool => str_starts_with((string) preg_replace('/^\[\d+ log lines\] /', '', $event), $prefix)
        ));
        $this->assertCount(1, $writes);

        return Yaml::parse(substr($writes[0], strpos($writes[0], "\n") + 1));
    }
}
