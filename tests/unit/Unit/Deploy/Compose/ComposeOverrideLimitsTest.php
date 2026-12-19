<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeOverride;
use App\Lib\Deploy\Compose\ServiceHardener;
use App\Lib\Deploy\Compose\ServiceLimits;
use App\Lib\Host\HostCpus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Compose's merge puts what an override sets in place of the run file's hardened value, so an override replaced the
 * memory held to the account, the 30 s stop grace and `unless-stopped`, and a service only the override defined got
 * none of the defaults. What the override sets is held as the run file holds a project's own compose file.
 */
class ComposeOverrideLimitsTest extends TestCase
{
    private const PROJECT = '/nonexistent-core-view/acct/project';

    private const ACCOUNT_MB = 512;

    protected function setUp(): void
    {
        parent::setUp();
        HostCpus::fake(4);
    }

    protected function tearDown(): void
    {
        HostCpus::fake(null);
        parent::tearDown();
    }

    /** The run file keeps a pids limit the project's own compose file sets; an override's is kept the same way. */
    public function test_the_bounds_an_override_sets_on_a_run_file_service_are_held(): void
    {
        $raw = "services:\n  app:\n    cpus: 8\n    mem_limit: 1500m\n    pids_limit: 3999\n    stop_grace_period: 1h\n    restart: always\n";

        $result = $this->harden($raw, ['app']);

        $this->assertSame([], $result['removed']);
        $app = Yaml::parse((string) $result['yaml'])['services']['app'];
        $this->assertSame(ServiceLimits::heldToAccount('1500m', self::ACCOUNT_MB), $app['mem_limit']);
        $this->assertNotSame('1500m', $app['mem_limit']);
        $this->assertSame('4', (string) $app['cpus']);
        $this->assertSame('30s', $app['stop_grace_period']);
        $this->assertSame('unless-stopped', $app['restart']);
        $this->assertSame(3999, $app['pids_limit']);
    }

    public function test_a_service_only_the_override_defines_gets_the_run_files_defaults(): void
    {
        $raw = "services:\n  app:\n    environment:\n      A: b\n  extra:\n    image: alpine:3.20\n    command: [sleep, \"120\"]\n";

        $result = $this->harden($raw, ['app']);

        $services = Yaml::parse((string) $result['yaml'])['services'];
        $this->assertSame(['environment' => ['A' => 'b']], $services['app']);
        $expected = ServiceHardener::harden('extra', ['image' => 'alpine:3.20', 'command' => ['sleep', '120']], self::ACCOUNT_MB, true, [], 'acct', self::PROJECT);
        $this->assertSame($expected, $services['extra']);
        $this->assertSame(ServiceHardener::LOG_OPTIONS, $services['extra']['logging']['options']);
        $this->assertArrayHasKey('mem_limit', $services['extra']);
        $this->assertArrayHasKey('cpus', $services['extra']);
        $this->assertSame(1024, $services['extra']['pids_limit']);
    }

    public function test_a_service_the_override_replaces_with_the_override_tag_gets_the_defaults_too(): void
    {
        $raw = "services:\n  app: !override\n    image: nginx:alpine\n    stop_grace_period: 1h\n";

        $result = $this->harden($raw, ['app']);

        $app = Yaml::parse((string) $result['yaml'], Yaml::PARSE_CUSTOM_TAGS)['services']['app'];
        $this->assertSame('override', $app->getTag());
        $this->assertSame('30s', $app->getValue()['stop_grace_period']);
        $this->assertArrayHasKey('mem_limit', $app->getValue());
        $this->assertArrayHasKey('pids_limit', $app->getValue());
        $this->assertArrayHasKey('logging', $app->getValue());
    }

    public function test_a_reset_memory_limit_is_removed(): void
    {
        $raw = "services:\n  app:\n    mem_limit: !reset null\n    ports: !reset []\n";

        $result = $this->harden($raw, ['app']);

        $this->assertSame(['app: mem_limit !reset'], $result['removed']);
        $app = Yaml::parse((string) $result['yaml'], Yaml::PARSE_CUSTOM_TAGS)['services']['app'];
        $this->assertArrayNotHasKey('mem_limit', $app);
        $this->assertSame('reset', $app['ports']->getTag());
    }

    public function test_a_memory_limit_given_under_deploy_resources_is_held_too(): void
    {
        $raw = "services:\n  app:\n    deploy:\n      resources:\n        limits:\n          memory: 8g\n";

        $result = $this->harden($raw, ['app']);

        $app = Yaml::parse((string) $result['yaml'])['services']['app'];
        $this->assertArrayNotHasKey('deploy', $app);
        $this->assertSame(ServiceLimits::heldToAccount('8g', self::ACCOUNT_MB), $app['mem_limit']);
    }

    public function test_a_json_file_log_without_a_size_is_rotated(): void
    {
        $result = $this->harden("services:\n  app:\n    logging:\n      driver: json-file\n", ['app']);

        $app = Yaml::parse((string) $result['yaml'])['services']['app'];
        $this->assertSame(ServiceHardener::LOG_OPTIONS, $app['logging']['options']);
    }

    public function test_an_override_within_the_bounds_still_comes_back_byte_for_byte(): void
    {
        $raw = "# kept\nservices:\n  app:\n    mem_limit: 128m\n    cpus: '0.5'\n    pids_limit: 200\n    stop_grace_period: 10s\n    restart: unless-stopped\n";

        $this->assertSame(['yaml' => $raw, 'removed' => []], $this->harden($raw, ['app']));
    }

    /**
     * @param  list<string>  $defined
     * @return array{yaml: ?string, removed: list<string>}
     */
    private function harden(string $raw, array $defined): array
    {
        return ComposeOverride::harden($raw, null, [], 'acct', self::PROJECT, self::ACCOUNT_MB, $defined);
    }
}
