<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An account is the tenant whose upstream quota pays for a refresh.
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->string('username')->unique(); // the database, not the queue, prevents duplicates

            // Last accepted upstream data. NULL likes means "never fetched", which is not the same as 0.
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->unsignedBigInteger('upstream_id')->nullable();
            $table->string('name')->nullable();
            $table->text('about')->nullable();
            $table->text('avatar_url')->nullable();
            $table->text('header_url')->nullable();
            $table->string('location')->nullable();
            $table->text('website')->nullable();
            $table->unsignedInteger('posts_count')->nullable();
            $table->unsignedInteger('photos_count')->nullable();
            $table->unsignedInteger('videos_count')->nullable();
            $table->unsignedBigInteger('subscribers_count')->nullable();
            $table->decimal('subscribe_price', 10, 2)->nullable();
            $table->boolean('is_verified')->nullable();
            $table->dateTime('joined_at')->nullable();
            $table->dateTime('last_seen_at')->nullable();
            $table->json('details')->nullable();

            // Refresh health: attempt, success and failure are separate facts.
            $table->dateTime('last_attempt_at')->nullable();
            $table->string('last_attempt_outcome', 32)->nullable();
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_failure_at')->nullable();
            $table->string('last_failure_kind', 32)->nullable();
            $table->string('last_failure_message')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->dateTime('next_refresh_at')->nullable();

            // The pending refresh cycle, if any. The token doubles as the "already queued" marker.
            $table->uuid('refresh_token')->nullable();
            $table->dateTime('refresh_queued_at')->nullable();
            $table->unsignedInteger('refresh_calls')->default(0);

            $table->timestamps();
            $table->index(['account_id', 'next_refresh_at']);
            $table->index(['account_id', 'refresh_token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
        Schema::dropIfExists('accounts');
    }
};
