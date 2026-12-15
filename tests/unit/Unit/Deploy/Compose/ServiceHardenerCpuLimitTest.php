<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ServiceHardener;
use App\Lib\Host\HostCpus;
use PHPUnit\Framework\TestCase;

/**
 * One CPU limit reaches Docker, and one it takes. Docker refuses a container with `cpus` beside `cpu_quota` or
 * `cpu_period` ("Conflicting options: Nano CPUs and CPU Quota cannot both be set") and a `cpus` above the host's
 * count ("range of CPUs is from 0.01 to 3.00"), so either failed the whole deploy with the daemon's text.
 */
class ServiceHardenerCpuLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        HostCpus::fake(3);
    }

    protected function tearDown(): void
    {
        HostCpus::fake(null);
        parent::tearDown();
    }

    public function test_a_quota_alone_becomes_the_services_cpus_instead_of_getting_the_default_beside_it(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'alpine:3.20', 'ports' => ['8080:80'], 'cpu_quota' => 100000]);

        $this->assertSame('1', $service['cpus']);
        $this->assertArrayNotHasKey('cpu_quota', $service);
        $this->assertArrayNotHasKey('cpu_period', $service);
    }

    public function test_a_quota_is_read_against_its_own_period(): void
    {
        $half = ServiceHardener::harden('app', ['image' => 'acme/app', 'cpu_quota' => 25000, 'cpu_period' => 50000]);
        $oneAndHalf = ServiceHardener::harden('app', ['image' => 'acme/app', 'cpu_quota' => '150000', 'cpu_period' => '100000']);

        $this->assertSame('0.5', $half['cpus']);
        $this->assertSame('1.5', $oneAndHalf['cpus']);
        foreach ([$half, $oneAndHalf] as $service) {
            $this->assertArrayNotHasKey('cpu_quota', $service);
            $this->assertArrayNotHasKey('cpu_period', $service);
        }
        $this->assertSame('2', $oneAndHalf['environment']['OMP_NUM_THREADS'], 'thread pools follow the converted limit');
    }

    public function test_cpus_named_beside_a_quota_wins_and_the_quota_goes(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '2', 'cpu_quota' => 100000000, 'cpu_period' => 100000]);

        $this->assertSame('2', $service['cpus']);
        $this->assertArrayNotHasKey('cpu_quota', $service);
        $this->assertArrayNotHasKey('cpu_period', $service);
    }

    public function test_a_period_or_a_quota_the_engine_cannot_read_leaves_the_default_alone(): void
    {
        $period = ServiceHardener::harden('app', ['image' => 'acme/app', 'cpu_period' => 50000]);
        $interpolated = ServiceHardener::harden('db', ['image' => 'postgres:16', 'cpu_quota' => '${DB_QUOTA:-50000}']);

        $this->assertSame('0.75', $period['cpus']);
        $this->assertArrayNotHasKey('cpu_period', $period);
        $this->assertSame('0.50', $interpolated['cpus']);
        $this->assertArrayNotHasKey('cpu_quota', $interpolated);
    }

    public function test_a_system_projects_quota_is_kept_as_its_limit(): void
    {
        $service = ServiceHardener::harden('panel', ['image' => 'acme/panel', 'cpu_quota' => 200000], systemProject: true);

        $this->assertSame('2', $service['cpus']);
        $this->assertArrayNotHasKey('cpu_quota', $service);
    }

    public function test_a_cpu_setting_of_no_limit_keeps_a_quota_it_does_not_conflict_with(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '0', 'cpu_quota' => 50000]);

        $this->assertSame('0', $service['cpus']);
        $this->assertSame(50000, $service['cpu_quota']);
    }

    public function test_cpus_above_the_hosts_count_is_held_to_it(): void
    {
        $this->assertSame('3', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => 64])['cpus']);
        $this->assertSame('3', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '64', 'cpu_quota' => 100000000])['cpus']);
        $this->assertSame('3', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpu_quota' => 6400000])['cpus']);
        $this->assertSame('3', ServiceHardener::harden('app', ['image' => 'acme/app', 'deploy' => ['resources' => ['limits' => ['cpus' => '8']]]])['cpus']);
        $this->assertSame('3', ServiceHardener::harden('panel', ['image' => 'acme/panel', 'cpus' => '8'], systemProject: true)['cpus']);
    }

    public function test_cpus_below_dockers_minimum_is_raised_to_it(): void
    {
        $this->assertSame('0.01', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '0.001'])['cpus']);
        $this->assertSame('0.01', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpu_quota' => 100])['cpus']);
    }

    public function test_cpus_within_the_host_or_interpolated_is_left_as_written(): void
    {
        $this->assertSame('2.5', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '2.5'])['cpus']);
        $this->assertSame(3, ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => 3])['cpus']);
        $this->assertSame('${CPUS:-64}', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '${CPUS:-64}'])['cpus']);
        $this->assertSame('-1', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '-1'])['cpus']);
    }
}
