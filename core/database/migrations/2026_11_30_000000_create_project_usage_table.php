<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per project with its latest disk use and this month's transfer and visitors, replacing the disk history
 * nothing read and the separate transfer table. Each existing project keeps its newest disk measurement and its
 * transfer; rows of deleted projects are left behind.
 */
return new class extends Migration
{
    private const EMPTY = [
        'files_bytes' => null, 'docker_bytes' => null, 'disk_measured_at' => null,
        'month' => null, 'used_bytes' => null, 'unique_visitors' => null, 'visits' => null, 'traffic_measured_at' => null,
    ];

    public function up(): void
    {
        Schema::create('project_usage', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->unsignedBigInteger('files_bytes')->nullable();
            $table->unsignedBigInteger('docker_bytes')->nullable();
            $table->dateTime('disk_measured_at')->nullable();
            $table->char('month', 7)->nullable();
            $table->unsignedBigInteger('used_bytes')->nullable();
            $table->unsignedBigInteger('unique_visitors')->nullable();
            $table->unsignedBigInteger('visits')->nullable();
            $table->dateTime('traffic_measured_at')->nullable();
        });

        $rows = array_replace_recursive($this->newestDiskRows(), $this->transferRows());
        foreach (array_chunk(array_values($rows), 200) as $chunk) {
            DB::table('project_usage')->insert(array_map(fn (array $row): array => $row + self::EMPTY, $chunk));
        }

        Schema::dropIfExists('project_disk_usage');
        Schema::dropIfExists('project_bandwidth_usage');
    }

    public function down(): void
    {
        Schema::create('project_disk_usage', function (Blueprint $table) {
            $table->id();
            $table->dateTime('timestamp');
            $table->string('username');
            $table->unsignedBigInteger('files_bytes')->nullable();
            $table->unsignedBigInteger('docker_bytes')->nullable();
            $table->index(['username', 'timestamp']);
            $table->index('timestamp');
        });
        Schema::create('project_bandwidth_usage', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->char('month', 7);
            $table->unsignedBigInteger('used_bytes');
            $table->dateTime('measured_at');
        });

        foreach (DB::table('project_usage')->get() as $row) {
            if ($row->disk_measured_at !== null) {
                DB::table('project_disk_usage')->insert([
                    'timestamp' => $row->disk_measured_at, 'username' => $row->username,
                    'files_bytes' => $row->files_bytes, 'docker_bytes' => $row->docker_bytes,
                ]);
            }
            if ($row->traffic_measured_at !== null) {
                DB::table('project_bandwidth_usage')->insert([
                    'username' => $row->username, 'month' => $row->month,
                    'used_bytes' => $row->used_bytes, 'measured_at' => $row->traffic_measured_at,
                ]);
            }
        }

        Schema::dropIfExists('project_usage');
    }

    /** @return array<string, array<string, mixed>> */
    private function newestDiskRows(): array
    {
        if (! Schema::hasTable('project_disk_usage')) {
            return [];
        }

        $newest = DB::table('project_disk_usage')->selectRaw('username, MAX(timestamp) AS newest')
            ->whereIn('username', DB::table('users')->select('username'))->groupBy('username');
        $rows = [];
        foreach (DB::table('project_disk_usage')
            ->joinSub($newest, 'newest', fn ($join) => $join->on('project_disk_usage.username', '=', 'newest.username')
                ->on('project_disk_usage.timestamp', '=', 'newest.newest'))
            ->get(['project_disk_usage.*']) as $row) {
            $rows[(string) $row->username] = [
                'username' => (string) $row->username,
                'files_bytes' => $row->files_bytes,
                'docker_bytes' => $row->docker_bytes,
                'disk_measured_at' => $row->timestamp,
            ];
        }

        return $rows;
    }

    /** @return array<string, array<string, mixed>> */
    private function transferRows(): array
    {
        if (! Schema::hasTable('project_bandwidth_usage')) {
            return [];
        }

        $rows = [];
        foreach (DB::table('project_bandwidth_usage')->whereIn('username', DB::table('users')->select('username'))->get() as $row) {
            $rows[(string) $row->username] = [
                'username' => (string) $row->username,
                'month' => $row->month,
                'used_bytes' => $row->used_bytes,
                'traffic_measured_at' => $row->measured_at,
            ];
        }

        return $rows;
    }
};
