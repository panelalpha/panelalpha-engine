<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the foreign key so a deleted token's rows keep its `token_id`, and a panel can
 * still list a user's calls by the ids of tokens they once held. The index stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_activity_logs', function (Blueprint $table) {
            $table->dropForeign(['token_id']);
        });
    }

    public function down(): void
    {
        DB::table('mcp_activity_logs')
            ->whereNotNull('token_id')
            ->whereNotIn('token_id', DB::table('personal_access_tokens')->select('id'))
            ->update(['token_id' => null]);

        Schema::table('mcp_activity_logs', function (Blueprint $table) {
            $table->foreign('token_id')->references('id')->on('personal_access_tokens')->onDelete('set null');
        });
    }
};
