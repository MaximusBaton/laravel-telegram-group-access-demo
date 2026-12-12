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
        Schema::table('access_codes', function (Blueprint $table) {
            // Set for codes created through the API: the caller's ID for the grant.
            $table->string('external_id', 191)->nullable()->unique()->after('plan_id');
            // The access the code was last used for, so revoking a grant can end it.
            $table->foreignId('membership_id')->nullable()->after('external_id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('access_codes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('membership_id');
            $table->dropColumn('external_id');
        });
    }
};
