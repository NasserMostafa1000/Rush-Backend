<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_details', 'collect_payment')) {
            Schema::table('order_details', function (Blueprint $table) {
                // Receiver at this drop-off pays the driver (payer = receiver).
                $table->boolean('collect_payment')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_details', 'collect_payment')) {
            Schema::table('order_details', function (Blueprint $table) {
                $table->dropColumn('collect_payment');
            });
        }
    }
};
