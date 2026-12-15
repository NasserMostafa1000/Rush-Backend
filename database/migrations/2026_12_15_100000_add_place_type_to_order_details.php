<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_details', function (Blueprint $table) {
            // home → apartment no. + building; work → office no. + building.
            // The unit number stays in *_apartment_number for both.
            if (! Schema::hasColumn('order_details', 'pickup_place_type')) {
                $table->string('pickup_place_type', 10)->nullable();
            }
            if (! Schema::hasColumn('order_details', 'dropoff_place_type')) {
                $table->string('dropoff_place_type', 10)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('order_details', function (Blueprint $table) {
            foreach (['pickup_place_type', 'dropoff_place_type'] as $col) {
                if (Schema::hasColumn('order_details', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
