<?php

namespace Tests\Integration\Usage;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** Disk history and the transfer table become one row per project, keeping each project's newest disk measurement. */
class ProjectUsageMigrationTest extends TestCase
{
    use InMemoryDatabase;

    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->migration = require database_path('migrations/2026_11_30_000000_create_project_usage_table.php');
        $this->migration->down();
    }

    public function test_each_project_keeps_its_newest_disk_measurement_and_its_transfer(): void
    {
        foreach (['shop', 'disk-only', 'traffic-only'] as $username) {
            $this->makeUser($username);
        }
        DB::table('project_disk_usage')->insert([
            ['timestamp' => '2026-11-29 09:00:00', 'username' => 'shop', 'files_bytes' => 1, 'docker_bytes' => 1],
            ['timestamp' => '2026-11-30 09:00:00', 'username' => 'shop', 'files_bytes' => 1000, 'docker_bytes' => null],
            ['timestamp' => '2026-11-30 09:00:00', 'username' => 'disk-only', 'files_bytes' => 5, 'docker_bytes' => 6],
            ['timestamp' => '2026-11-30 09:00:00', 'username' => 'deleted', 'files_bytes' => 5, 'docker_bytes' => 6],
        ]);
        DB::table('project_bandwidth_usage')->insert([
            ['username' => 'shop', 'month' => '2026-11', 'used_bytes' => 4096, 'measured_at' => '2026-11-30 08:00:00'],
            ['username' => 'traffic-only', 'month' => '2026-11', 'used_bytes' => 7, 'measured_at' => '2026-11-30 08:00:00'],
            ['username' => 'deleted', 'month' => '2026-11', 'used_bytes' => 7, 'measured_at' => '2026-11-30 08:00:00'],
        ]);

        $this->migration->up();

        $this->assertFalse(Schema::hasTable('project_disk_usage'));
        $this->assertFalse(Schema::hasTable('project_bandwidth_usage'));
        $rows = DB::table('project_usage')->orderBy('username')->get()->keyBy('username');
        $this->assertSame(['disk-only', 'shop', 'traffic-only'], $rows->keys()->all(), 'a deleted project is left behind');
        $this->assertSame(
            [1000, null, '2026-11-30 09:00:00', '2026-11', 4096, null, '2026-11-30 08:00:00'],
            [(int) $rows['shop']->files_bytes, $rows['shop']->docker_bytes, $rows['shop']->disk_measured_at, $rows['shop']->month,
                (int) $rows['shop']->used_bytes, $rows['shop']->unique_visitors, $rows['shop']->traffic_measured_at],
        );
        $this->assertNull($rows['disk-only']->traffic_measured_at);
        $this->assertNull($rows['traffic-only']->disk_measured_at);
    }

    public function test_rolling_back_restores_both_tables(): void
    {
        $this->makeUser('shop');
        DB::table('project_disk_usage')->insert(['timestamp' => '2026-11-30 09:00:00', 'username' => 'shop', 'files_bytes' => 1000, 'docker_bytes' => 2]);
        DB::table('project_bandwidth_usage')->insert(['username' => 'shop', 'month' => '2026-11', 'used_bytes' => 4096, 'measured_at' => '2026-11-30 08:00:00']);
        $this->migration->up();

        $this->migration->down();

        $this->assertFalse(Schema::hasTable('project_usage'));
        $this->assertSame([[1000, 2]], DB::table('project_disk_usage')->get()->map(fn ($r) => [(int) $r->files_bytes, (int) $r->docker_bytes])->all());
        $this->assertSame([4096], DB::table('project_bandwidth_usage')->pluck('used_bytes')->map(fn ($b) => (int) $b)->all());
    }
}
