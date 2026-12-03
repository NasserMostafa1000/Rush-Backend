<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cache_invalidation_outbox', function (Blueprint $table) {
            $table->id();
            $table->json('payload');
            $table->timestamp('available_at')->useCurrent();
            $table->timestamp('processed_at')->nullable()->index();
            $table->timestamps();
            $table->index(['processed_at', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cache_invalidation_outbox');
    }
};
