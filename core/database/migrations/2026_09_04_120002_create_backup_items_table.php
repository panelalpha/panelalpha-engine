<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** MySQL keys hold 3072 bytes, and 1024 utf8mb4 characters take 4096: its unique covers this many. */
    private const MYSQL_UNIQUE_PREFIX = 760;

    public function up(): void
    {
        $mysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::create('backup_items', function (Blueprint $table) use ($mysql) {
            $table->id();
            $table->foreignId('backup_id')->constrained()->cascadeOnDelete();
            $table->string('remote_path', 1024);
            $table->unsignedBigInteger('size_bytes');
            $table->json('details')->nullable();
            $table->timestamps();

            if (! $mysql) {
                $table->unique(['backup_id', 'remote_path']);
            }
            $table->index('backup_id');
        });

        if ($mysql) {
            DB::statement('ALTER TABLE backup_items ADD UNIQUE backup_items_backup_id_remote_path_unique (backup_id, remote_path('.self::MYSQL_UNIQUE_PREFIX.'))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_items');
    }
};
