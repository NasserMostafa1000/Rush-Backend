<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_files', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            // Folder taxonomy under MEDIA_ROOT, e.g. profiles, drivers/id, invoices
            $table->string('folder', 120)->index();
            // Relative path stored on domain tables, e.g. rush/profiles/01H….jpg
            $table->string('path', 500)->unique();
            $table->string('disk', 40)->default('public');
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_files');
    }
};
