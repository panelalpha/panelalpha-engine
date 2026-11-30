<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A project's samples and its containers' samples share one table per resolution: a project row has container_id ''
 * (not NULL, so the hourly key still holds for it), a container row its id.
 */
return new class extends Migration
{
    private const SAMPLE_COLUMNS = 'timestamp, username, container_id, name, service, cpu_percent, memory_bytes, memory_limit_bytes';

    public function up(): void
    {
        $this->addContainerColumns('project_metrics');
        $this->addContainerColumns('project_metrics_hourly');
        Schema::table('project_metrics_hourly', function (Blueprint $table) {
            $table->dropUnique(['username', 'timestamp']);
            $table->unique(['username', 'container_id', 'timestamp']);
        });

        $this->copy('project_container_metrics', 'project_metrics', ', cpu_usage_usec');
        $this->copy('project_container_metrics_hourly', 'project_metrics_hourly', ', samples');

        Schema::dropIfExists('project_container_metrics');
        Schema::dropIfExists('project_container_metrics_hourly');
    }

    public function down(): void
    {
        Schema::create('project_container_metrics', function (Blueprint $table) {
            $table->id();
            $table->dateTime('timestamp');
            $table->string('username');
            $table->string('container_id', 64);
            $table->string('name')->nullable();
            $table->string('service')->nullable();
            $table->float('cpu_percent')->nullable();
            $table->unsignedBigInteger('memory_bytes')->nullable();
            $table->unsignedBigInteger('memory_limit_bytes')->nullable();
            $table->unsignedBigInteger('cpu_usage_usec')->nullable();
            $table->index(['username', 'timestamp']);
            $table->index('timestamp');
        });
        Schema::create('project_container_metrics_hourly', function (Blueprint $table) {
            $table->id();
            $table->dateTime('timestamp');
            $table->string('username');
            $table->string('container_id', 64);
            $table->string('name')->nullable();
            $table->string('service')->nullable();
            $table->float('cpu_percent')->nullable();
            $table->unsignedBigInteger('memory_bytes')->nullable();
            $table->unsignedBigInteger('memory_limit_bytes')->nullable();
            $table->unsignedInteger('samples');
            $table->unique(['container_id', 'timestamp']);
            $table->index(['username', 'timestamp']);
            $table->index('timestamp');
        });

        $this->moveContainersBack('project_metrics', 'project_container_metrics', ', cpu_usage_usec');
        $this->moveContainersBack('project_metrics_hourly', 'project_container_metrics_hourly', ', samples');

        Schema::table('project_metrics_hourly', function (Blueprint $table) {
            $table->dropUnique(['username', 'container_id', 'timestamp']);
            $table->unique(['username', 'timestamp']);
        });
        foreach (['project_metrics', 'project_metrics_hourly'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['container_id', 'name', 'service']);
            });
        }
    }

    private function addContainerColumns(string $name): void
    {
        Schema::table($name, function (Blueprint $table) {
            $table->string('container_id', 64)->default('')->after('username');
            $table->string('name')->nullable()->after('container_id');
            $table->string('service')->nullable()->after('name');
        });
    }

    private function copy(string $from, string $to, string $extra): void
    {
        if (Schema::hasTable($from)) {
            $columns = self::SAMPLE_COLUMNS.$extra;
            DB::statement("INSERT INTO {$to} ({$columns}) SELECT {$columns} FROM {$from}");
        }
    }

    private function moveContainersBack(string $from, string $to, string $extra): void
    {
        $columns = self::SAMPLE_COLUMNS.$extra;
        DB::statement("INSERT INTO {$to} ({$columns}) SELECT {$columns} FROM {$from} WHERE container_id <> ''");
        DB::table($from)->where('container_id', '<>', '')->delete();
    }
};
