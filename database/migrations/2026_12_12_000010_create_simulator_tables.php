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
        // Used only with TELEGRAM_DRIVER=fake: what "Telegram" itself knows in the simulator.

        // Fictional Telegram accounts.
        Schema::create('simulated_users', function (Blueprint $table) {
            $table->bigInteger('id')->primary();
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('username')->nullable();
            $table->boolean('has_blocked_bot')->default(false);
            $table->timestamps();
        });

        // Who is in the simulated group, as Telegram sees it.
        Schema::create('simulated_chat_members', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('chat_id');
            $table->bigInteger('user_id');
            // creator, administrator, member or left
            $table->string('status', 16);
            $table->timestamps();

            $table->unique(['chat_id', 'user_id']);
        });

        // Updates the simulator sent to the webhook; the auto-increment ID is the update_id.
        Schema::create('simulated_updates', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('type', 32);
            $table->json('payload');
            $table->timestamp('created_at', 6);
        });

        // Microseconds, so the simulator can show the chat in the right order.
        Schema::table('fake_bot_calls', function (Blueprint $table) {
            $table->timestamp('created_at', 6)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fake_bot_calls', function (Blueprint $table) {
            $table->timestamp('created_at')->change();
        });
        Schema::dropIfExists('simulated_updates');
        Schema::dropIfExists('simulated_chat_members');
        Schema::dropIfExists('simulated_users');
    }
};
