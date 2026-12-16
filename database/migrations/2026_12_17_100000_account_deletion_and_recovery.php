<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->softDeletes();
            // Phone/email/social ids are freed on deletion (so the number can sign up
            // again); the originals stay here for support and audits.
            $table->json('deleted_identity')->nullable();
            $table->string('deletion_reason', 500)->nullable();
        });

        Schema::create('account_recovery_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('method', 20); // email | emergency_phone | identity
            $table->string('old_phone', 32);
            $table->string('new_phone', 32);
            $table->string('contact_email')->nullable();
            $table->string('emirates_id', 32)->nullable();
            $table->string('id_front_path')->nullable();
            $table->string('selfie_path')->nullable();
            $table->boolean('evidence_verified')->default(false);
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('admin_note', 1000)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_recovery_requests');
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['deleted_identity', 'deletion_reason']);
        });
    }
};
