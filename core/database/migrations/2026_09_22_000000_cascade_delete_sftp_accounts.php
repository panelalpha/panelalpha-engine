<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes SFTP accounts whose project is gone, then adds the foreign key that removes them with their project.
 * `user_id` is widened to unsigned first, since MySQL refuses a foreign key across that mismatch with
 * `users.id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sftp_accounts')
            ->whereNotIn('user_id', DB::table('users')->select('id'))
            ->delete();

        Schema::table('sftp_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->change();
        });

        Schema::table('sftp_accounts', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sftp_accounts', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });
    }
};
