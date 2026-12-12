<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // One row per person per group: the current access and where the person is in the group.
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('group_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('access_code_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('starts_at')->nullable();
            // Null with an active status means lifetime access.
            $table->dateTime('ends_at')->nullable();
            $table->string('status', 16);
            $table->string('group_state', 16)->default('not_joined');
            $table->string('removal_error')->nullable();
            // When the scheduler should try the removal again; null for errors that retries cannot fix.
            $table->timestamp('removal_retry_at')->nullable();
            $table->timestamps();

            $table->unique(['member_id', 'group_id']);
            $table->index(['status', 'ends_at']);
            $table->index(['group_state', 'removal_retry_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
