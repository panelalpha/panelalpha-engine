<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A project can be deleted while its completed backups are kept. A kept backup has no project (`user_id` null) and
 * carries what the project was: when it was deleted, its kind, its MySQL prefix and a snapshot of its rows, with the
 * password hashes of its MySQL users apart, under the `encrypted` cast. Its name stays in `username`. A backup still
 * attached to a project goes with it, as before.
 *
 * MySQL refuses to change a column a foreign key uses, so the key goes first and comes back on the nullable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('backups', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });

        Schema::table('backups', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->timestamp('project_deleted_at')->nullable()->index();
            $table->string('project_kind', 16)->nullable();
            $table->string('mysql_prefix')->nullable();
            $table->json('deleted_project')->nullable();
            $table->text('mysql_password_hashes')->nullable();
        });
    }

    /** A kept backup has no project to go back to, so it is never dropped by a rollback: delete those first. */
    public function down(): void
    {
        $kept = DB::table('backups')->whereNull('user_id')->count();
        if ($kept > 0) {
            throw new RuntimeException(
                "Cannot roll back while {$kept} backup(s) of deleted projects are kept: delete them first (pae backup:kept:list)."
            );
        }

        Schema::table('backups', function (Blueprint $table) {
            $table->dropIndex(['project_deleted_at']);
            $table->dropColumn(['project_deleted_at', 'project_kind', 'mysql_prefix', 'deleted_project', 'mysql_password_hashes']);
            $table->dropForeign(['user_id']);
        });

        Schema::table('backups', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });

        Schema::table('backups', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
