<?php

namespace Tests\Integration\Hub;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** Container samples move into the project tables, project rows keyed by container_id '', and back on rollback. */
class ProjectMetricsMigrationTest extends TestCase
{
    use InMemoryDatabase;

    private const CONTAINER = 'abcdef0123456789';

    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->migration = require database_path('migrations/2026_12_01_000000_merge_container_metrics_into_project_metrics.php');
        $this->migration->down();
        $this->seedSeparateTables();
    }

    public function test_container_rows_join_the_project_tables(): void
    {
        $this->migration->up();

        $this->assertFalse(Schema::hasTable('project_container_metrics'));
        $this->assertFalse(Schema::hasTable('project_container_metrics_hourly'));
        $this->assertSame(
            [['', null, 10.0, 111], [self::CONTAINER, 'app', 4.0, 222]],
            DB::table('project_metrics')->orderBy('container_id')->get()
                ->map(fn ($r) => [$r->container_id, $r->service, (float) $r->cpu_percent, (int) $r->cpu_usage_usec])->all(),
        );
        $this->assertSame(
            [['', 60], [self::CONTAINER, 59]],
            DB::table('project_metrics_hourly')->orderBy('container_id')->get()->map(fn ($r) => [$r->container_id, (int) $r->samples])->all(),
        );
    }

    public function test_the_hourly_key_holds_for_project_rows_too(): void
    {
        $this->migration->up();

        $this->expectException(QueryException::class);
        DB::table('project_metrics_hourly')->insert(['timestamp' => '2026-11-30 09:00:00', 'username' => 'shop', 'cpu_percent' => 1, 'samples' => 1]);
    }

    public function test_rolling_back_splits_them_again(): void
    {
        $this->migration->up();

        $this->migration->down();

        $this->assertSame([10.0], DB::table('project_metrics')->pluck('cpu_percent')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([self::CONTAINER], DB::table('project_container_metrics')->pluck('container_id')->all());
        $this->assertSame([60], DB::table('project_metrics_hourly')->pluck('samples')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([59], DB::table('project_container_metrics_hourly')->pluck('samples')->map(fn ($v) => (int) $v)->all());
        $this->assertFalse(Schema::hasColumn('project_metrics', 'container_id'));
    }

    private function seedSeparateTables(): void
    {
        $at = '2026-11-30 09:01:00';
        $hour = '2026-11-30 09:00:00';
        DB::table('project_metrics')->insert(['timestamp' => $at, 'username' => 'shop', 'cpu_percent' => 10, 'cpu_usage_usec' => 111]);
        DB::table('project_container_metrics')->insert([
            'timestamp' => $at, 'username' => 'shop', 'container_id' => self::CONTAINER, 'name' => 'shop-app-1', 'service' => 'app',
            'cpu_percent' => 4, 'cpu_usage_usec' => 222,
        ]);
        DB::table('project_metrics_hourly')->insert(['timestamp' => $hour, 'username' => 'shop', 'cpu_percent' => 10, 'samples' => 60]);
        DB::table('project_container_metrics_hourly')->insert([
            'timestamp' => $hour, 'username' => 'shop', 'container_id' => self::CONTAINER, 'name' => 'shop-app-1', 'service' => 'app',
            'cpu_percent' => 4, 'samples' => 59,
        ]);
    }
}
