<?php

namespace Tests\Integration\Host;

use App\Lib\Host\ProjectDisk;
use App\Models\Admin;
use App\Models\User;
use App\System\Privileged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/** Disk use per project, measured in the background and read from the database. */
class ProjectDiskTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        $this->app->forgetInstance('encrypter');
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    }

    public function test_the_host_script_is_valid_bash_and_quotes_every_project(): void
    {
        $script = LocalRoot::script(Privileged::host()->projectDisk(['shop' => '/home/shop', 'o_brien' => '/home/o_brien/']));
        $path = (string) tempnam(sys_get_temp_dir(), 'disk-');
        file_put_contents($path, $script);
        exec('bash -n ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        @unlink($path);

        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString("set -- 'shop' '/home/shop' 'o_brien' '/home/o_brien' ", $script);
    }

    /** The script itself, on real directories: files and ~/docker apart, a missing home skipped. */
    public function test_the_host_script_measures_files_and_docker_apart(): void
    {
        exec('du --version 2>/dev/null', $version);
        if (!str_contains(implode("\n", $version), 'GNU')) {
            $this->markTestSkipped('needs GNU du, as on the host');
        }

        $home = sys_get_temp_dir() . '/disk-home-' . bin2hex(random_bytes(4));
        mkdir($home . '/docker/volumes', 0777, true);
        file_put_contents($home . '/index.php', str_repeat('a', 300_000));
        file_put_contents($home . '/docker/volumes/db', str_repeat('b', 2_000_000));

        try {
            $script = LocalRoot::script(Privileged::host()->projectDisk(['shop' => $home, 'gone' => $home . '-missing']), ['homes' => sys_get_temp_dir()]);
            $out = shell_exec('bash -c ' . escapeshellarg($script));
            $read = ProjectDisk::parse((string) $out);
        } finally {
            exec('rm -rf ' . escapeshellarg($home));
        }

        $this->assertSame(['shop'], array_keys($read));
        $this->assertGreaterThanOrEqual(300_000, $read['shop']['files_bytes']);
        $this->assertLessThan(2_000_000, $read['shop']['files_bytes'], '~/docker is not counted as files');
        $this->assertGreaterThanOrEqual(2_000_000, $read['shop']['docker_bytes']);
    }

    public function test_parse_keeps_what_it_can_read(): void
    {
        $read = ProjectDisk::parse("D\tshop\t1000\t5000\nD\tstatic\t200\t\nD\tbroken\t\t\nnoise\nD\t\t1\t1\n");

        $this->assertSame([
            'shop' => ['files_bytes' => 1000, 'docker_bytes' => 5000],
            'static' => ['files_bytes' => 200, 'docker_bytes' => null],
        ], $read);
    }

    public function test_sample_stores_known_projects_and_latest_reads_the_newest(): void
    {
        $this->project('shop');
        $files = 1000;
        $disk = new ProjectDisk(function (array $argv) use (&$files): string {
            return "D\tshop\t{$files}\t5000\nD\tstranger\t1\t1\n";
        });

        $this->assertNull(ProjectDisk::latest('shop'));
        $this->assertSame(1, $disk->sample(Carbon::parse('2026-10-07 09:00:00', 'UTC')));
        $files = 3000;
        $disk->sample(Carbon::parse('2026-10-07 09:15:00', 'UTC'));

        $this->assertSame(0, DB::table('project_usage')->where('username', 'stranger')->count());
        $this->assertSame(1, DB::table('project_usage')->where('username', 'shop')->count(), 'only the latest is kept');
        $this->assertSame([
            'files_bytes' => 3000,
            'docker_bytes' => 5000,
            'total_bytes' => 8000,
            'measured_at' => '2026-10-07T09:15:00Z',
        ], ProjectDisk::latest('shop'));
    }

    public function test_a_failed_host_run_writes_nothing(): void
    {
        $this->project('shop');
        $disk = new ProjectDisk(fn (array $argv): string => throw new \RuntimeException('nsenter failed'));

        $this->assertSame(0, $disk->sample());
        $this->assertSame(0, DB::table('project_usage')->count());
    }

    public function test_a_project_whose_walk_times_out_loses_only_its_own_row(): void
    {
        foreach (['shop', 'slow', 'blog'] as $username) {
            $this->project($username);
        }
        $disk = new ProjectDisk(function (array $argv): string {
            $plain = LocalRoot::plain($argv);
            $script = (string) end($plain);
            if (str_contains($script, "'slow'")) {
                throw new \RuntimeException('The process exceeded the timeout of 600 seconds.');
            }
            $username = str_contains($script, "'shop'") ? 'shop' : 'blog';

            return "D\t{$username}\t100\t200\n";
        });

        $this->assertSame(2, $disk->sample());
        $this->assertSame(['blog', 'shop'], DB::table('project_usage')->orderBy('username')->pluck('username')->all());
    }

    public function test_every_project_carries_its_disk_use_without_running_du(): void
    {
        $this->project('shop', ['disk_space_limit' => 2048]);
        $this->project('blog', ['disk_space_limit' => -1]);
        $this->project('fresh');
        foreach (['shop' => [1000, 5000], 'blog' => [7, null]] as $username => [$files, $docker]) {
            DB::table('project_usage')->insert([
                'disk_measured_at' => '2026-10-07 09:15:00', 'username' => $username, 'files_bytes' => $files, 'docker_bytes' => $docker,
            ]);
        }
        $token = Admin::rootAccount()->createToken('admin', ['*'])->plainTextToken;

        $projects = collect($this->withToken($token)->getJson('/api/projects/all')->assertOk()->json('data'))->keyBy('username');

        $this->assertSame([
            'files_bytes' => 1000,
            'docker_bytes' => 5000,
            'total_bytes' => 6000,
            'limit_bytes' => 2048 * 1024 * 1024,
            'measured_at' => '2026-10-07T09:15:00Z',
        ], $projects['shop']['disk']);
        $this->assertSame(-1, $projects['blog']['disk']['limit_bytes'], '-1 is unlimited, never scaled');
        $this->assertNull($projects['blog']['disk']['docker_bytes']);
        $this->assertSame(7, $projects['blog']['disk']['total_bytes']);
        $this->assertNull($projects['fresh']['disk'], 'not measured yet');
    }

    public function test_an_engine_not_migrated_yet_still_serves_its_projects(): void
    {
        $this->project('shop');
        DB::statement('DROP TABLE project_usage');
        $token = Admin::rootAccount()->createToken('admin', ['*'])->plainTextToken;

        $this->assertNull(ProjectDisk::latest('shop'));
        $this->withToken($token)->getJson('/api/projects/all')->assertOk()->assertJsonPath('data.0.disk', null);
    }

    public function test_a_row_left_by_a_project_deleted_during_its_walk_is_dropped_by_the_next_sample(): void
    {
        $this->project('shop');
        DB::table('project_usage')->insert(['username' => 'deleted', 'files_bytes' => 1, 'docker_bytes' => 1, 'disk_measured_at' => '2026-10-07 09:00:00']);

        (new ProjectDisk(fn (array $argv): string => "D\tshop\t1000\t5000\n"))->sample(Carbon::parse('2026-10-07 09:15:00', 'UTC'));

        $this->assertSame(['shop'], DB::table('project_usage')->pluck('username')->all());
    }

    public function test_each_walk_is_the_last_measurement_of_its_hour(): void
    {
        $this->project('shop');
        $files = 1000;
        $disk = new ProjectDisk(function (array $argv) use (&$files): string {
            return "D\tshop\t{$files}\t5000\n";
        });

        $disk->sample(Carbon::parse('2026-10-07 09:00:00', 'UTC'));
        $files = 3000;
        $disk->sample(Carbon::parse('2026-10-07 09:45:00', 'UTC'));
        $disk->sample(Carbon::parse('2026-10-07 10:00:00', 'UTC'));

        $this->assertSame(
            [['2026-10-07 09:00:00', 3000, 5000, 0], ['2026-10-07 10:00:00', 3000, 5000, 0]],
            DB::table('project_metrics_hourly')->where('username', 'shop')->where('container_id', '')->orderBy('timestamp')->get()
                ->map(fn (object $r): array => [$r->timestamp, (int) $r->files_bytes, (int) $r->docker_bytes, (int) $r->samples])->all(),
        );
    }

    public function test_the_history_of_a_project_deleted_during_its_walk_is_dropped(): void
    {
        $this->project('shop');
        $disk = new ProjectDisk(function (array $argv): string {
            DB::table('users')->where('username', 'shop')->delete();

            return "D\tshop\t1000\t5000\n";
        });

        $disk->sample(Carbon::parse('2026-10-07 09:15:00', 'UTC'));

        $this->assertSame(0, DB::table('project_metrics_hourly')->where('username', 'shop')->count());
        $this->assertSame(0, DB::table('project_usage')->where('username', 'shop')->count());
    }

    public function test_a_disk_sample_keeps_the_transfer_on_the_same_row(): void
    {
        $this->project('shop');
        DB::table('project_usage')->insert([
            'username' => 'shop', 'month' => '2026-10', 'used_bytes' => 4096, 'unique_visitors' => 3, 'visits' => 9,
            'traffic_measured_at' => '2026-10-07 09:00:00',
        ]);

        (new ProjectDisk(fn (array $argv): string => "D\tshop\t1000\t5000\n"))->sample(Carbon::parse('2026-10-07 09:15:00', 'UTC'));

        $row = DB::table('project_usage')->where('username', 'shop')->first();
        $this->assertSame([1000, 5000, 4096, 3, 9], [(int) $row->files_bytes, (int) $row->docker_bytes, (int) $row->used_bytes, (int) $row->unique_visitors, (int) $row->visits]);
    }

    /** @param array<string, mixed> $details */
    private function project(string $username, array $details = []): User
    {
        $user = new User();
        $user->forceFill([
            'username' => $username,
            'domain' => $username . '.example.com',
            'details' => $details,
            'status' => 'active',
        ])->save();

        return $user;
    }
}
