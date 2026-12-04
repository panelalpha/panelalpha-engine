<?php

namespace Tests\Integration\Hub;

use App\Lib\Host\ApiFeatures;
use App\Lib\Host\MetricBuckets;
use App\Lib\Host\ProjectStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** CPU and memory per project (its DinD container) and per container inside it. */
class ProjectMetricsTest extends HubTestCase
{
    private const INNER = '39beaea46ea41bef038340d1aa445ec7ba7c48c64d0dad7c3456ac5c7f78e8e0';

    public function test_the_whole_host_run_is_time_limited(): void
    {
        $this->assertLessThan(60, ProjectStats::HOST_TIMEOUT_SECONDS, 'shorter than the sampling interval');
    }

    public function test_parse_reads_both_levels_and_drops_reclaimable_cache(): void
    {
        $out = "P\tshop\t76701696\t1073741824\t1701696\t143214671\n"
            . "C\tshop\t" . self::INNER . "\tproject-app-1\tapp\t52428800\tmax\t428800\t900000\n"
            . "C\tshop\tbuildkit\tx\ty\t1\t1\t1\t1\n"
            . "garbage\n";

        $read = ProjectStats::parse($out);

        $this->assertSame(['memory' => 75000000, 'limit' => 1073741824, 'usec' => 143214671], $read['projects']['shop']);
        $this->assertCount(1, $read['containers'], 'only hex container ids');
        $this->assertSame([
            'username' => 'shop', 'id' => self::INNER, 'name' => 'project-app-1', 'service' => 'app',
            'memory' => 52000000, 'limit' => 1073741824, 'usec' => 900000,
        ], $read['containers'][0]);
        $this->assertFalse($read['listed'], 'no L line, so a project it did not name may still run');
    }

    public function test_the_l_line_says_every_running_container_was_checked(): void
    {
        $this->assertTrue(ProjectStats::parse("P\tshop\t1\tmax\t0\t1\nL\n")['listed']);
        $this->assertTrue(ProjectStats::parse("L\n")['listed'], 'nothing running is a full listing too');
        $this->assertFalse(ProjectStats::parse("L\tx\n")['listed']);
    }

    public function test_a_container_limit_above_its_project_is_reported_as_the_project_limit(): void
    {
        $out = "P\tshop\t1\t4294967296\t0\t1\n"
            . "C\tshop\t" . self::INNER . "\tproject-web-1\tweb\t1\t8589934592\t0\t1\n";

        $this->assertSame(4294967296, ProjectStats::parse($out)['containers'][0]['limit']);
    }

    public function test_a_container_limit_below_its_project_is_kept(): void
    {
        $out = "P\tshop\t1\t4294967296\t0\t1\n"
            . "C\tshop\t" . self::INNER . "\tproject-db-1\tdb\t1\t536870912\t0\t1\n";

        $this->assertSame(536870912, ProjectStats::parse($out)['containers'][0]['limit']);
    }

    public function test_a_container_without_a_project_reading_keeps_its_own_limit(): void
    {
        $out = "C\tshop\t" . self::INNER . "\tproject-web-1\tweb\t1\t8589934592\t0\t1\n"
            . "C\tblog\t" . self::INNER . "\tproject-web-1\tweb\t1\tmax\t0\t1\n";

        $read = ProjectStats::parse($out)['containers'];

        $this->assertSame(8589934592, $read[0]['limit']);
        $this->assertNull($read[1]['limit']);
    }

    public function test_cpu_percent_is_cpu_time_over_wall_time(): void
    {
        $at = Carbon::parse('2026-10-01 10:00:00', 'UTC');

        $this->assertNull(ProjectStats::cpuPercent(null, 5, $at));
        // 30 s of CPU in 60 s is half a core.
        $this->assertSame(50.0, ProjectStats::cpuPercent(['usec' => 0, 'at' => $at], 30_000_000, $at->copy()->addMinute()));
        // Two cores flat out.
        $this->assertSame(200.0, ProjectStats::cpuPercent(['usec' => 0, 'at' => $at], 120_000_000, $at->copy()->addMinute()));
        // The container restarted and its counter began again.
        $this->assertNull(ProjectStats::cpuPercent(['usec' => 9_000_000, 'at' => $at], 10, $at->copy()->addMinute()));
    }

    public function test_sample_writes_both_levels_and_cpu_from_the_previous_sample(): void
    {
        $this->project('shop');
        $usec = 1_000_000;
        $stats = new ProjectStats(function (array $argv) use (&$usec): string {
            return "P\tshop\t100\t1000\t0\t{$usec}\n"
                . "C\tshop\t" . self::INNER . "\tproject-app-1\tapp\t60\tmax\t0\t{$usec}\n";
        });

        $first = Carbon::parse('2026-10-01 10:00:00', 'UTC');
        $this->assertSame(['projects' => 1, 'containers' => 1], $stats->sample($first));
        $usec += 6_000_000;
        $stats->sample($first->copy()->addMinute());

        $rows = DB::table('project_metrics')->where('container_id', '')->orderBy('timestamp')->get();
        $this->assertNull($rows[0]->cpu_percent);
        $this->assertEqualsWithDelta(10.0, (float) $rows[1]->cpu_percent, 0.001);
        $inner = DB::table('project_metrics')->where('container_id', self::INNER)->orderBy('timestamp')->get();
        $this->assertEqualsWithDelta(10.0, (float) $inner[1]->cpu_percent, 0.001);
        $this->assertSame('app', $inner[1]->service);
    }

    public function test_each_sample_records_whether_it_saw_every_running_container(): void
    {
        $this->project('shop');
        $listed = true;
        $stats = new ProjectStats(function () use (&$listed): string {
            return "P\tshop\t100\t1000\t0\t1\n" . ($listed ? "L\n" : '');
        });
        $first = Carbon::parse('2026-10-01 10:00:00', 'UTC');

        $stats->sample($first);
        $listed = false;
        $stats->sample($first->copy()->addMinute());

        $this->assertSame(
            [['2026-10-01 10:00:00', 1], ['2026-10-01 10:01:00', 0]],
            DB::table('project_sample_runs')->orderBy('timestamp')->get()->map(fn ($r) => [$r->timestamp, (int) $r->listed])->all()
        );
        $this->assertSame('2026-10-01 10:00:00', ProjectStats::listedAt($first->copy()->addMinutes(2))?->format('Y-m-d H:i:s'));
        $this->assertNull(ProjectStats::listedAt($first->copy()->addMinutes(6)), 'older than a recent sample');
    }

    public function test_a_failing_host_read_writes_nothing_but_the_run(): void
    {
        $this->project('shop');
        $stats = new ProjectStats(fn (): string => throw new \RuntimeException('nsenter failed'));

        $this->assertSame(['projects' => 0, 'containers' => 0], $stats->sample());
        $this->assertSame(0, DB::table('project_metrics')->count());
        $this->assertSame([0], DB::table('project_sample_runs')->pluck('listed')->map(fn ($v) => (int) $v)->all());
        $this->assertNull(ProjectStats::listedAt());
    }

    public function test_the_project_carries_its_latest_usage(): void
    {
        $this->project('shop');
        $this->project('idle');
        $now = Carbon::now('UTC');
        $this->row('project_metrics', $now->copy()->subMinute(), ['cpu_percent' => 3.456, 'memory_bytes' => 75000000, 'memory_limit_bytes' => 1073741824]);
        $this->row('project_metrics', $now->copy()->subHour(), ['username' => 'idle']);

        $projects = collect($this->withToken($this->adminToken())->getJson('/api/projects/all')->assertOk()->json('data'));

        $this->assertSame(
            ['cpu_percent' => 3.46, 'memory_bytes' => 75000000, 'memory_limit_bytes' => 1073741824],
            array_diff_key($projects->firstWhere('username', 'shop')['usage'], ['sampled_at' => 1])
        );
        $this->assertNull($projects->firstWhere('username', 'idle')['usage'], 'stale samples are not "now"');
    }

    public function test_project_history_uses_the_server_buckets(): void
    {
        $this->project('shop');
        $now = Carbon::now('UTC');
        foreach ([5, 90, 13 * 60] as $ago) {
            $this->row('project_metrics', $now->copy()->subMinutes($ago), ['cpu_percent' => 20, 'memory_bytes' => 1000, 'memory_limit_bytes' => 4000]);
        }
        // 7d and 30d read the hourly averages.
        ProjectStats::rollup($now);

        foreach (MetricBuckets::RANGES as $range => [, $bucket]) {
            $body = $this->withToken($this->adminToken())->getJson("/api/projects/shop/metrics/history?range={$range}")->assertOk()->json();

            $this->assertSame($bucket, $body['meta']['bucket_seconds']);
            $filled = array_values(array_filter($body['data'], fn (array $p): bool => count($p) > 1));
            $this->assertNotEmpty($filled, $range);
            $this->assertEquals(['period' => $filled[0]['period'], 'cpu_percent' => 20.0, 'memory_bytes' => 1000, 'memory_limit_bytes' => 4000], $filled[0]);
        }

        $this->withToken($this->adminToken())->getJson('/api/projects/shop/metrics/history?range=12h')->assertUnprocessable();
        $this->withToken($this->adminToken())->getJson('/api/projects/nope/metrics/history')->assertNotFound();
    }

    public function test_containers_now_and_over_a_range(): void
    {
        $this->project('shop');
        $now = Carbon::now('UTC');
        foreach ([3, 2] as $ago) {
            $at = $now->copy()->subMinutes($ago);
            $this->row('project_metrics', $at, ['container_id' => self::INNER, 'name' => 'project-app-1', 'service' => 'app', 'cpu_percent' => 1.5, 'memory_bytes' => 52000000]);
            $this->row('project_metrics', $at, ['container_id' => str_repeat('a', 64), 'name' => 'project-db-1', 'service' => 'db', 'cpu_percent' => 0.5, 'memory_bytes' => 300000000]);
        }

        $now_ = $this->withToken($this->adminToken())->getJson('/api/projects/shop/containers/metrics')->assertOk()->json('data');
        $this->assertSame(['project-app-1', 'project-db-1'], array_column($now_, 'name'));
        $this->assertSame(['container_id', 'name', 'service', 'cpu_percent', 'memory_bytes', 'memory_limit_bytes', 'sampled_at'], array_keys($now_[0]));
        $this->assertSame(52000000, $now_[0]['memory_bytes']);

        $ranged = $this->withToken($this->adminToken())->getJson('/api/projects/shop/containers/metrics?range=1h')->assertOk()->json();
        $this->assertSame(60, $ranged['meta']['bucket_seconds']);
        $this->assertCount(2, $ranged['data']);
        $this->assertSame(['container_id', 'name', 'service', 'history'], array_keys($ranged['data'][0]));
        $this->assertCount(60, $ranged['data'][0]['history']);
    }

    public function test_a_project_chart_lines_up_with_the_server_chart(): void
    {
        $this->project('shop');
        $token = $this->adminToken();

        Carbon::setTestNow(Carbon::now('UTC'));
        try {
            foreach (array_keys(MetricBuckets::RANGES) as $range) {
                $server = $this->withToken($token)->getJson("/api/metrics/history?range={$range}")->assertOk()->json();
                $project = $this->withToken($token)->getJson("/api/projects/shop/metrics/history?range={$range}")->assertOk()->json();

                $this->assertSame($server['meta'], $project['meta'], $range);
                $this->assertSame(array_column($server['data'], 'period'), array_column($project['data'], 'period'), $range);
            }
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame('24h', $this->withToken($token)->getJson('/api/metrics/history')->assertOk()->json('meta.range'));
        $this->withToken($token)->getJson('/api/metrics/history?range=12h')->assertUnprocessable()->assertJsonValidationErrors(['range']);
    }

    public function test_rollup_averages_complete_hours_once(): void
    {
        $now = Carbon::parse('2026-10-01 12:30:00', 'UTC');
        foreach ([[10, 0, 10, 100], [10, 30, 30, 300], [11, 15, 50, 500], [12, 10, 99, 999]] as [$h, $m, $cpu, $mem]) {
            $at = Carbon::parse(sprintf('2026-10-01 %02d:%02d:00', $h, $m), 'UTC');
            $this->row('project_metrics', $at, ['cpu_percent' => $cpu, 'memory_bytes' => $mem, 'memory_limit_bytes' => 4000]);
            $this->row('project_metrics', $at, ['container_id' => self::INNER, 'name' => 'project-app-1', 'service' => 'app', 'cpu_percent' => $cpu, 'memory_bytes' => $mem]);
        }

        $this->assertSame(4, ProjectStats::rollup($now), 'two complete hours, two levels');
        $this->assertSame(2, ProjectStats::rollup($now), 'a rerun rewrites only the last averaged hour');
        $this->assertSame(4, DB::table('project_metrics_hourly')->count(), 'and duplicates nothing');

        $hours = DB::table('project_metrics_hourly')->where('container_id', '')->orderBy('timestamp')->get();
        $this->assertSame(['2026-10-01 10:00:00', '2026-10-01 11:00:00'], $hours->pluck('timestamp')->all());
        $this->assertEqualsWithDelta(20.0, (float) $hours[0]->cpu_percent, 0.001);
        $this->assertSame(200, (int) $hours[0]->memory_bytes);
        $this->assertSame(2, (int) $hours[0]->samples);
        $this->assertNull($hours[0]->service, 'the project row names no container');
        $container = DB::table('project_metrics_hourly')->where('container_id', self::INNER)->orderBy('timestamp')->get();
        $this->assertSame(['app', 'app'], $container->pluck('service')->all());

        ProjectStats::rollup($now->copy()->addHour());
        $this->assertSame(3, DB::table('project_metrics_hourly')->where('container_id', '')->count(), 'the 12:00 hour completes; only it is new');
    }

    public function test_minute_rows_keep_two_days_and_hourly_rows_thirty(): void
    {
        $now = Carbon::now('UTC');
        $this->row('project_metrics', $now->copy()->subHours(49), ['cpu_percent' => 1]);
        $this->row('project_metrics', $now->copy()->subHours(47), ['cpu_percent' => 1]);
        foreach ([31, 29] as $days) {
            DB::table('project_metrics_hourly')->insert([
                'timestamp' => $now->copy()->subDays($days)->startOfHour()->format('Y-m-d H:i:s'),
                'username' => 'shop', 'cpu_percent' => 1, 'samples' => 60,
            ]);
        }

        $this->artisan('metrics:prune')->assertExitCode(0);

        $this->assertSame(1, DB::table('project_metrics')->count());
        $hourly = DB::table('project_metrics_hourly')->pluck('timestamp')->all();
        $this->assertCount(2, $hourly, 'the 29-day hour stays, the 47-hour sample was averaged in');
        $this->assertSame(
            $now->copy()->subHours(47)->startOfHour()->format('Y-m-d H:i:s'),
            max($hourly)
        );
    }

    public function test_long_ranges_read_hourly_averages_past_the_minute_rows(): void
    {
        $this->project('shop');
        DB::table('project_metrics_hourly')->insert([
            'timestamp' => Carbon::now('UTC')->subDays(6)->startOfHour()->format('Y-m-d H:i:s'),
            'username' => 'shop', 'cpu_percent' => 42, 'memory_bytes' => 5000, 'memory_limit_bytes' => 9000, 'samples' => 60,
        ]);

        $body = $this->withToken($this->adminToken())->getJson('/api/projects/shop/metrics/history?range=7d')->assertOk()->json();

        $filled = array_values(array_filter($body['data'], fn (array $p): bool => count($p) > 1));
        $this->assertCount(1, $filled);
        $this->assertEquals(42, $filled[0]['cpu_percent']);
        $this->assertSame(5000, $filled[0]['memory_bytes']);
    }

    /** @param array<string, mixed> $values */
    public function test_a_disk_walk_and_the_rollup_each_keep_the_others_values_on_the_hour(): void
    {
        $now = Carbon::parse('2026-10-01 12:30:00', 'UTC');
        $this->row('project_metrics', Carbon::parse('2026-10-01 11:10:00', 'UTC'), ['cpu_percent' => 40, 'memory_bytes' => 400, 'memory_limit_bytes' => 4000]);

        ProjectStats::recordDisk('shop', Carbon::parse('2026-10-01 11:20:00', 'UTC'), 1000, 5000);
        ProjectStats::recordDisk('shop', Carbon::parse('2026-10-01 12:05:00', 'UTC'), 1100, 5100);
        $this->assertSame(1, ProjectStats::rollup($now), 'a disk row of the running hour does not stop the rollup');
        ProjectStats::recordDisk('shop', Carbon::parse('2026-10-01 11:50:00', 'UTC'), 1200, 5200);
        ProjectStats::rollup($now);

        $hours = DB::table('project_metrics_hourly')->where('container_id', '')->orderBy('timestamp')->get();
        $this->assertSame(['2026-10-01 11:00:00', '2026-10-01 12:00:00'], $hours->pluck('timestamp')->all());
        $this->assertEqualsWithDelta(40.0, (float) $hours[0]->cpu_percent, 0.001);
        $this->assertSame([1, 1200, 5200], [(int) $hours[0]->samples, (int) $hours[0]->files_bytes, (int) $hours[0]->docker_bytes], 'the last walk of the hour wins, and the rollup keeps it');
        $this->assertSame([0, null, 1100], [(int) $hours[1]->samples, $hours[1]->cpu_percent, (int) $hours[1]->files_bytes], 'an hour with only a walk');
    }

    public function test_history_carries_the_last_disk_measurement_of_each_bucket(): void
    {
        $this->project('shop');
        $now = Carbon::now('UTC');
        $hour = $now->copy()->subHours(3)->startOfHour();
        $this->row('project_metrics_hourly', $hour, ['container_id' => '', 'cpu_percent' => 20, 'memory_bytes' => 1000, 'memory_limit_bytes' => 4000, 'samples' => 60]);
        ProjectStats::recordDisk('shop', $hour->copy()->addMinutes(10), 1000, 5000);
        ProjectStats::recordDisk('shop', $hour->copy()->addMinutes(50), 2000, 6000);
        ProjectStats::recordDisk('shop', $hour->copy()->addHour()->addMinutes(5), 3000, null);
        $token = $this->adminToken();

        $week = collect($this->withToken($token)->getJson('/api/projects/shop/metrics/history?range=7d')->assertOk()->json('data'))->keyBy('period');
        $this->assertEquals(
            ['period' => $hour->format('Y-m-d H:i:s'), 'cpu_percent' => 20.0, 'memory_bytes' => 1000, 'memory_limit_bytes' => 4000,
                'files_bytes' => 2000, 'docker_bytes' => 6000, 'total_bytes' => 8000],
            $week[$hour->format('Y-m-d H:i:s')],
        );
        $next = $hour->copy()->addHour()->format('Y-m-d H:i:s');
        $this->assertSame(['period' => $next, 'files_bytes' => 3000, 'docker_bytes' => null, 'total_bytes' => 3000], $week[$next], 'an hour with only a walk adds no CPU or memory');

        $day = collect($this->withToken($token)->getJson('/api/projects/shop/metrics/history?range=24h')->assertOk()->json('data'))->keyBy('period');
        $this->assertSame(2000, $day[$hour->format('Y-m-d H:i:s')]['files_bytes'], 'under an hour, the bucket the hour starts in');
        $this->assertArrayNotHasKey('files_bytes', $day[$hour->copy()->addMinutes(10)->format('Y-m-d H:i:s')]);

        $this->assertContains('project_disk_history', ApiFeatures::ALL);
    }

    public function test_cpu_and_memory_readers_skip_an_hour_that_holds_only_a_disk_measurement(): void
    {
        $this->project('shop');
        $hour = Carbon::now('UTC')->subHours(2)->startOfHour();
        ProjectStats::recordDisk('shop', $hour, 1000, 5000);

        $this->assertSame([], ProjectStats::totalsBetween(['shop'], $hour->copy()->subDay(), $hour->copy()->addDay(), 3600));
    }

    public function test_the_cli_prints_the_same_history(): void
    {
        $this->project('shop');
        ProjectStats::recordDisk('shop', Carbon::now('UTC')->subHours(2), 1000, 5000);

        $api = $this->withToken($this->adminToken())->getJson('/api/projects/shop/metrics/history?range=7d')->assertOk()->json();
        Artisan::call('project:metrics:history', ['project' => 'shop', '--range' => '7d']);
        $this->assertSame($api, json_decode(Artisan::output(), true));

        $this->assertThrows(fn () => Artisan::call('project:metrics:history', ['project' => 'shop', '--range' => '12h']), ValidationException::class);
    }

    public function test_rolling_the_migration_back_drops_the_hours_that_hold_only_disk(): void
    {
        $hour = Carbon::parse('2026-10-01 11:00:00', 'UTC');
        $this->row('project_metrics_hourly', $hour, ['container_id' => '', 'cpu_percent' => 20, 'samples' => 60]);
        ProjectStats::recordDisk('shop', $hour, 1000, 5000);
        ProjectStats::recordDisk('shop', $hour->copy()->addHour(), 1100, 5100);

        (require base_path('database/migrations/2026_11_29_000000_add_disk_to_project_metrics_hourly.php'))->down();

        $this->assertSame([60], DB::table('project_metrics_hourly')->pluck('samples')->map(fn ($n) => (int) $n)->all());
        (require base_path('database/migrations/2026_11_29_000000_add_disk_to_project_metrics_hourly.php'))->up();
    }

    public function test_an_engine_coming_from_2_4_0_keeps_its_disk_history_hour_by_hour(): void
    {
        $this->project('shop');
        $this->project('blog');
        $this->rollBackTo240();
        $this->assertTrue(Schema::hasTable('project_disk_usage') && Schema::hasTable('project_container_metrics_hourly'), 'the 2.4.0 tables are back');

        foreach (['09:00' => 1000, '09:15' => 1100, '09:45' => 1200, '10:15' => 1300] as $at => $files) {
            DB::table('project_disk_usage')->insert(['timestamp' => "2026-10-01 {$at}:00", 'username' => 'shop', 'files_bytes' => $files, 'docker_bytes' => 5000]);
        }
        DB::table('project_disk_usage')->insert(['timestamp' => '2026-10-01 09:30:00', 'username' => 'deleted', 'files_bytes' => 1, 'docker_bytes' => 1]);
        DB::table('project_metrics_hourly')->insert(['timestamp' => '2026-10-01 09:00:00', 'username' => 'shop', 'cpu_percent' => 20, 'memory_bytes' => 400, 'memory_limit_bytes' => 4000, 'samples' => 60]);
        DB::table('project_container_metrics_hourly')->insert(['timestamp' => '2026-10-01 09:00:00', 'username' => 'shop', 'container_id' => self::INNER, 'name' => 'project-app-1', 'service' => 'app', 'cpu_percent' => 5, 'memory_bytes' => 100, 'samples' => 60]);

        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);

        $this->assertFalse(Schema::hasTable('project_disk_usage'));
        $rows = DB::table('project_metrics_hourly')->where('username', 'shop')->orderBy('timestamp')->orderBy('container_id')->get()
            ->map(fn (object $r): array => [$r->timestamp, $r->container_id, (int) $r->samples, $r->cpu_percent === null ? null : (float) $r->cpu_percent, $r->files_bytes === null ? null : (int) $r->files_bytes])->all();
        $this->assertSame([
            ['2026-10-01 09:00:00', '', 60, 20.0, 1200],
            ['2026-10-01 09:00:00', self::INNER, 60, 5.0, null],
            ['2026-10-01 10:00:00', '', 0, null, 1300],
        ], $rows, 'the last measurement of each hour, on the project row beside its CPU');
        $this->assertSame(0, DB::table('project_metrics_hourly')->where('username', 'deleted')->count(), 'a deleted project brings nothing');
        $this->assertSame(1300, (int) DB::table('project_usage')->where('username', 'shop')->value('files_bytes'));

        $this->rollBackTo240();
        $this->assertSame(
            ['2026-10-01 09:00:00' => 1200, '2026-10-01 10:00:00' => 1300, '2026-10-01 10:15:00' => 1300],
            DB::table('project_disk_usage')->where('username', 'shop')->orderBy('timestamp')->pluck('files_bytes', 'timestamp')->map(fn ($v) => (int) $v)->all(),
            'a rollback gives the hourly history back to 2.4.0\'s table',
        );
        $this->assertSame(1, DB::table('project_metrics_hourly')->count(), 'and keeps only the hours that hold CPU');
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    }

    private function rollBackTo240(): void
    {
        $since = DB::table('migrations')->where('migration', '>=', '2026_11_29_000000')->count();
        Artisan::call('migrate:rollback', ['--database' => 'sqlite', '--force' => true, '--step' => $since]);
    }

    private function row(string $table, Carbon $at, array $values): void
    {
        DB::table($table)->insert(['timestamp' => $at->format('Y-m-d H:i:s'), 'username' => 'shop'] + $values);
    }
}
