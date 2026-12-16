<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing is now a per-km price per vehicle (motorcycle = standard_price,
 * car = car_price_per_km). Rush is a flat fee, so the rush km price and the
 * flat vehicle surcharge are gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->decimal('car_price_per_km', 12, 2)->nullable()->after('standard_price');
        });
        DB::table('services')->update(['car_price_per_km' => DB::raw('standard_price')]);
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('rushing_time_price');
        });
        Schema::table('service_transportations', function (Blueprint $table) {
            $table->dropColumn('surcharge_price');
        });
    }

    public function down(): void
    {
        Schema::table('service_transportations', function (Blueprint $table) {
            $table->decimal('surcharge_price', 12, 2)->default(0);
        });
        Schema::table('services', function (Blueprint $table) {
            $table->decimal('rushing_time_price', 12, 2)->nullable();
            $table->dropColumn('car_price_per_km');
        });
    }
};
