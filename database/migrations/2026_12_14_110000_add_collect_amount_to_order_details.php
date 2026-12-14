<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('order_details', 'collect_amount')) {
            Schema::table('order_details', function (Blueprint $table) {
                // Goods value the driver collects from this receiver for the sender.
                $table->decimal('collect_amount', 10, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_details', 'collect_amount')) {
            Schema::table('order_details', function (Blueprint $table) {
                $table->dropColumn('collect_amount');
            });
        }
    }
};
