<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether the engine put the address on the host interface, so deleting its project takes off only an address the engine added. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_assigned', function (Blueprint $table) {
            $table->boolean('added_to_host')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ip_assigned', function (Blueprint $table) {
            $table->dropColumn('added_to_host');
        });
    }
};
