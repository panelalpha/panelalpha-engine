<?php

namespace Tests\Integration\Project;

use App\Lib\Host\ProjectDisk;
use App\Lib\Host\ProjectStats;
use App\Lib\Project\ProjectDeleter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** A deleted project's metrics and disk measurements go with it, so a project created again under its name has none. */
class ProjectDeleterMetricsTest extends TestCase
{
    use InMemoryDatabase;

    /** Rows each sample() leaves per project: the project's own row and its container's, one usage row. */
    private const TABLES = [
        'project_metrics' => 2,
        'project_metrics_hourly' => 2,
        'project_usage' => 1,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        Queue::fake();
    }

    public function test_deleting_a_project_forgets_its_metrics_and_keeps_the_others(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind']);
        $this->sample('shop');
        $this->sample('other');

        $this->deleter()->delete($user);

        foreach (self::TABLES as $table => $rows) {
            $this->assertSame(0, DB::table($table)->where('username', 'shop')->count(), $table);
            $this->assertSame($rows, DB::table($table)->where('username', 'other')->count(), $table);
        }
        $this->assertNull(ProjectDisk::latest('shop'));
        $this->assertSame([], ProjectStats::latestOf(['shop']));
    }

    private function sample(string $username): void
    {
        $at = now('UTC')->format('Y-m-d H:i:s');
        $hour = now('UTC')->startOfHour()->format('Y-m-d H:i:s');
        $container = ['container_id' => $username . '-c1', 'name' => 'app', 'service' => 'app'];
        DB::table('project_metrics')->insert(['timestamp' => $at, 'username' => $username, 'cpu_percent' => 1.0]);
        DB::table('project_metrics_hourly')->insert(['timestamp' => $hour, 'username' => $username, 'cpu_percent' => 1.0, 'samples' => 1]);
        DB::table('project_metrics')->insert(['timestamp' => $at, 'username' => $username, 'cpu_percent' => 1.0] + $container);
        DB::table('project_metrics_hourly')->insert(['timestamp' => $hour, 'username' => $username, 'cpu_percent' => 1.0, 'samples' => 1] + $container);
        DB::table('project_usage')->insert(['disk_measured_at' => $at, 'username' => $username, 'files_bytes' => 1, 'docker_bytes' => 1]);
    }

    private function deleter(): ProjectDeleter
    {
        return new class () extends ProjectDeleter {
            protected function destroy(User $user, bool $keepBackups): array
            {
                return [];
            }
        };
    }
}
