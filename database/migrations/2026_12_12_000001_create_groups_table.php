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
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            // Telegram IDs are 64-bit; supergroup IDs are negative.
            $table->bigInteger('chat_id')->unique();
            $table->string('title');
            // The bot's own status in the chat: administrator, member, left, kicked...
            $table->string('bot_status', 32)->nullable();
            $table->boolean('can_invite_users')->default(false);
            $table->boolean('can_restrict_members')->default(false);
            // Invite link with creates_join_request, created by the bot.
            $table->string('invite_link')->nullable();
            $table->timestamp('rights_checked_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};
