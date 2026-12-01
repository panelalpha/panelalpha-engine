<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A store this engine only reads from: nothing is written into it or deleted from it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_containers', function (Blueprint $table) {
            $table->boolean('read_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('backup_containers', function (Blueprint $table) {
            $table->dropColumn('read_only');
        });
    }
};
