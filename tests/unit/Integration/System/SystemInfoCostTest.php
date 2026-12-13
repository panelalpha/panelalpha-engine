<?php

namespace Tests\Integration\System;

use App\Auth\TokenAbilities;
use App\Http\Controllers\SystemController;
use App\Lib\Deploy\Telemetry\HostFacts;
use App\Support\ServerTiming;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingSystem;
use Tests\TestCase;

/**
 * GET /system/info keeps the host's facts (`docker info`) and the account-container list (`docker ps`), each a broker
 * call, for a minute, and says what each part took (Server-Timing) so the next slow part is found without a profiler.
 */
class SystemInfoCostTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['cache.default' => 'array']);
        Cache::flush();
        HostFacts::resetProbeCache();
    }

    public function test_the_hosts_facts_are_asked_of_docker_once_a_minute(): void
    {
        $system = new RecordingSystem();
        $system->output = '{"Name":"host-1","OperatingSystem":"Debian","KernelVersion":"6.12"}';
        $host = new \ReflectionMethod(SystemController::class, 'host');
        $admin = TokenAbilities::fromList([TokenAbilities::EVERYTHING]);

        $first = $host->invoke(null, $admin, $system);
        HostFacts::resetProbeCache();
        $second = $host->invoke(null, $admin, $system);

        $this->assertSame('host-1', $first['hostname']);
        $this->assertSame($first, $second);
        $this->assertCount(1, $system->commands, 'docker info once');

        $this->travel(SystemController::INFO_CACHE_SECONDS + 1)->seconds();
        HostFacts::resetProbeCache();
        $host->invoke(null, $admin, $system);
        $this->assertCount(2, $system->commands, 'and again after a minute');
    }

    public function test_a_token_scoped_to_projects_sees_no_host(): void
    {
        $system = new RecordingSystem();
        $scoped = TokenAbilities::fromList(TokenAbilities::build(api: true, mcp: false, projects: ['alice']));

        $this->assertNull((new \ReflectionMethod(SystemController::class, 'host'))->invoke(null, $scoped, $system));
        $this->assertSame([], $system->commands);
    }

    /**
     * The route left out `host` for such a token, yet handed it the update run's pid, log directory and revision, the
     * default store's path on disk and the LiteSpeed web panel's port, user and serial number.
     */
    public function test_a_token_scoped_to_projects_sees_none_of_the_hosts_runs_paths_or_panel(): void
    {
        $data = [
            'version' => '2.5.1',
            'default_backup_container' => ['id' => 1, 'name' => 'local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local'],
            'webserver' => ['slug' => 'nginx-proxy', 'metadata' => ['web_panel_port' => '7080', 'web_panel_username' => 'admin', 'serial_number' => 'SERIAL']],
            'latest_update' => ['pid' => 769193, 'logs_path' => '/opt/panelalpha/log/engine-updates/latest', 'reason' => 'Updating within 2.5.0'],
            'latest_webserver_change' => ['pid' => 4242, 'logs_path' => '/opt/panelalpha/log/webserver/latest'],
        ];
        $filter = new \ReflectionMethod(SystemController::class, 'withoutHostDetails');
        $scoped = TokenAbilities::fromList(TokenAbilities::build(api: true, mcp: false, projects: ['alice']));

        $seen = $filter->invoke(null, $scoped, $data);

        $this->assertSame('2.5.1', $seen['version']);
        $this->assertSame(['id' => 1, 'name' => 'local', 'driver' => 'local'], $seen['default_backup_container']);
        $this->assertSame(['slug' => 'nginx-proxy', 'metadata' => []], $seen['webserver']);
        $this->assertNull($seen['latest_update']);
        $this->assertNull($seen['latest_webserver_change']);
        $this->assertSame($data, $filter->invoke(null, TokenAbilities::fromList([TokenAbilities::EVERYTHING]), $data));
    }

    public function test_the_account_container_list_is_kept_a_minute_per_scope(): void
    {
        $system = new RecordingSystem();
        $orphans = new \ReflectionMethod(SystemController::class, 'orphanAccountContainers');
        $admin = TokenAbilities::fromList([TokenAbilities::EVERYTHING]);

        $orphans->invoke(null, $system, $admin);
        $orphans->invoke(null, $system, $admin);
        $this->assertCount(1, $system->commands);

        $orphans->invoke(null, $system, TokenAbilities::fromList(TokenAbilities::build(api: true, mcp: false, projects: ['alice'])));
        $this->assertCount(2, $system->commands, 'another scope is its own report');
    }

    public function test_server_timing_names_each_part_and_its_milliseconds(): void
    {
        $timing = new ServerTiming;

        $this->assertSame(7, $timing->measure('host', static fn (): int => 7));
        $timing->measure('orphans', static fn () => usleep(2000));

        $this->assertMatchesRegularExpression('/^host;dur=\d+\.\d, orphans;dur=\d+\.\d$/', $timing->header());
        $this->assertGreaterThanOrEqual(2.0, $timing->parts()['orphans']);
    }

    public function test_every_broker_backed_part_of_system_info_is_timed(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/SystemController.php'));
        $info = substr($source, (int) strpos($source, 'public function info()'), 4000);

        foreach (['certificate', 'host', 'webserver', 'webserver_change', 'update', 'secrets', 'orphans', 'tenant_firewall', 'host_firewall'] as $part) {
            $this->assertStringContainsString("\$timing->measure('{$part}'", $info, $part);
        }
        $this->assertStringContainsString("'Server-Timing' => \$timing->header()", $info);
    }
}
