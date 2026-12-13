<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('offer_search_radius_m')->default(5000)->after('offer_notify_count');
            $table->timestamp('offer_radius_expanded_at')->nullable()->after('offer_search_radius_m');

            $table->decimal('per_km_rate', 10, 2)->nullable()->after('distance_km');
            $table->decimal('distance_fee', 10, 2)->nullable()->after('per_km_rate');
            $table->decimal('vehicle_fee', 10, 2)->nullable()->after('distance_fee');
            $table->decimal('app_commission', 10, 2)->nullable()->after('vehicle_fee');
            $table->decimal('location_change_fee', 10, 2)->nullable()->after('app_commission');
            $table->decimal('location_change_km', 10, 2)->nullable()->after('location_change_fee');
            $table->decimal('return_distance_km', 10, 2)->nullable()->after('location_change_km');
            $table->decimal('return_per_km_rate', 10, 2)->nullable()->after('return_distance_km');
            $table->decimal('return_distance_fee', 10, 2)->nullable()->after('return_per_km_rate');
            $table->decimal('cancellation_fee_total', 10, 2)->nullable()->after('return_distance_fee');
            $table->string('cancelled_by', 32)->nullable()->after('cancellation_reason');
            $table->timestamp('dropoff_wait_started_at')->nullable()->after('picked_up_at');
            $table->json('pricing_breakdown')->nullable()->after('cancellation_fee_total');
        });

        Schema::table('order_details', function (Blueprint $table) {
            $table->timestamp('pickup_arrived_at')->nullable()->after('inside_the_package');
            $table->decimal('pickup_arrived_latitude', 10, 7)->nullable()->after('pickup_arrived_at');
            $table->decimal('pickup_arrived_longitude', 10, 7)->nullable()->after('pickup_arrived_latitude');
            $table->timestamp('dropoff_arrived_at')->nullable()->after('pickup_arrived_longitude');
            $table->decimal('dropoff_arrived_latitude', 10, 7)->nullable()->after('dropoff_arrived_at');
            $table->decimal('dropoff_arrived_longitude', 10, 7)->nullable()->after('dropoff_arrived_latitude');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'offer_search_radius_m',
                'offer_radius_expanded_at',
                'per_km_rate',
                'distance_fee',
                'vehicle_fee',
                'app_commission',
                'location_change_fee',
                'location_change_km',
                'return_distance_km',
                'return_per_km_rate',
                'return_distance_fee',
                'cancellation_fee_total',
                'cancelled_by',
                'dropoff_wait_started_at',
                'pricing_breakdown',
            ]);
        });

        Schema::table('order_details', function (Blueprint $table) {
            $table->dropColumn([
                'pickup_arrived_at',
                'pickup_arrived_latitude',
                'pickup_arrived_longitude',
                'dropoff_arrived_at',
                'dropoff_arrived_latitude',
                'dropoff_arrived_longitude',
            ]);
        });
    }
};
