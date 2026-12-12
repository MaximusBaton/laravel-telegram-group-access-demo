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
        Schema::create('membership_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);
            // The end date the reminder was about: after an extension, new reminders are due.
            $table->dateTime('ends_at');
            $table->string('status', 16);
            $table->timestamps();

            // A reminder is claimed by inserting this row, so it is never sent twice.
            $table->unique(['membership_id', 'kind', 'ends_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('membership_reminders');
    }
};
