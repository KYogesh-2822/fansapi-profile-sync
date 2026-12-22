<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('external_key')->unique();
            $table->timestamp('rate_limited_until')->nullable()->index();
            $table->unsignedInteger('consecutive_429s')->default(0);
            $table->timestamps();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id')->unique();
            $table->string('username')->nullable();
            $table->unsignedBigInteger('likes_count')->default(0);

            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->string('last_failure_code', 64)->nullable();
            $table->text('last_failure_reason')->nullable();

            $table->timestamp('source_updated_at')->nullable();

            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamp('refresh_pending_at')->nullable()->index();

            $table->timestamps();
        });

        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('profile_id')->constrained()->cascadeOnDelete();
            $table->string('job_id')->nullable()->index();
            $table->unsignedSmallInteger('attempt_number')->default(1);
            $table->string('status', 32)->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
        Schema::dropIfExists('profiles');
        Schema::dropIfExists('accounts');
    }
};