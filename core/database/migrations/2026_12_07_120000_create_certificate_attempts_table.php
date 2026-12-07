<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a project domain's automatic certificate may be tried again. Keyed by name, so a renamed or re-added domain starts
 * from the beginning instead of inheriting another name's wait.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('domain')->unique();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('last_reason', 1024)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_attempts');
    }
};
