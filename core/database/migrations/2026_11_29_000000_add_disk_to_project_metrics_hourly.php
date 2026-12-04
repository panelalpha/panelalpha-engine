<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A project's own hourly row also holds the disk walk's last measurement in that hour, so its disk use has a history
 * beside its CPU and memory. An hour with a walk but no CPU sample yet has samples 0.
 *
 * Dated before create_project_usage_table, which drops project_disk_usage: an engine coming from 2.4.0 brings that
 * table's history over first, the last measurement of each hour, for every project that still exists. One that ran
 * the drop already has no history to bring.
 */
return new class extends Migration
{
    private const HOURLY = 'project_metrics_hourly';

    private const HISTORY = 'project_disk_usage';

    public function up(): void
    {
        Schema::table(self::HOURLY, function (Blueprint $table) {
            $table->unsignedBigInteger('files_bytes')->nullable()->after('samples');
            $table->unsignedBigInteger('docker_bytes')->nullable()->after('files_bytes');
        });

        if (Schema::hasTable(self::HISTORY)) {
            $this->bringHistory();
        }
    }

    /**
     * An hour that holds only a disk measurement goes, since an engine without disk history reads it as a CPU sample.
     * Back on 2.4.0's table, the hourly history goes into it, so a rollback keeps what an upgrade brought.
     */
    public function down(): void
    {
        if (Schema::hasTable(self::HISTORY)) {
            $this->returnHistory();
        }
        DB::table(self::HOURLY)->where('samples', 0)->delete();
        Schema::table(self::HOURLY, function (Blueprint $table) {
            $table->dropColumn(['files_bytes', 'docker_bytes']);
        });
    }

    private function bringHistory(): void
    {
        $projectRow = Schema::hasColumn(self::HOURLY, 'container_id') ? ['container_id' => ''] : [];
        $key = array_merge(['username'], array_keys($projectRow), ['timestamp']);
        $usernames = DB::table(self::HISTORY)->whereIn('username', DB::table('users')->select('username'))
            ->distinct()->orderBy('username')->pluck('username');

        foreach ($usernames as $username) {
            $hours = [];
            foreach (DB::table(self::HISTORY)->where('username', $username)->orderBy('timestamp')->orderBy('id')->get() as $row) {
                $hour = Carbon::parse((string) $row->timestamp, 'UTC')->startOfHour()->format('Y-m-d H:i:s');
                $hours[$hour] = ['timestamp' => $hour, 'username' => (string) $username, 'samples' => 0]
                    + $projectRow + ['files_bytes' => $row->files_bytes, 'docker_bytes' => $row->docker_bytes];
            }
            foreach (array_chunk(array_values($hours), 200) as $chunk) {
                DB::table(self::HOURLY)->upsert($chunk, $key, ['files_bytes', 'docker_bytes']);
            }
        }
    }

    private function returnHistory(): void
    {
        $rows = DB::table(self::HOURLY)
            ->when(Schema::hasColumn(self::HOURLY, 'container_id'), fn ($q) => $q->where('container_id', ''))
            ->where(fn ($q) => $q->whereNotNull('files_bytes')->orWhereNotNull('docker_bytes'))
            ->orderBy('timestamp')
            ->get(['timestamp', 'username', 'files_bytes', 'docker_bytes'])
            ->map(fn (object $row): array => (array) $row)
            ->all();
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table(self::HISTORY)->insert($chunk);
        }
    }
};
