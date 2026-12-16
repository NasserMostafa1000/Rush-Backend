<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            // Edits by an approved driver wait here until the admin approves them;
            // the old data and documents stay live meanwhile.
            $table->json('pending_changes')->nullable()->after('verification_note');
            $table->timestamp('pending_submitted_at')->nullable()->after('pending_changes');
            // Fields the admin asked the driver to fix (status changes_requested).
            $table->json('requested_fields')->nullable()->after('pending_submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->dropColumn(['pending_changes', 'pending_submitted_at', 'requested_fields']);
        });
    }
};
