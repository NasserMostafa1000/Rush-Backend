<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_details', function (Blueprint $table) {
            $table->string('pickup_building_name', 120)->nullable()->after('pickup_address');
            $table->string('pickup_apartment_number', 40)->nullable()->after('pickup_building_name');
            $table->string('dropoff_building_name', 120)->nullable()->after('dropoff_address');
            $table->string('dropoff_apartment_number', 40)->nullable()->after('dropoff_building_name');
        });
    }

    public function down(): void
    {
        Schema::table('order_details', function (Blueprint $table) {
            $table->dropColumn([
                'pickup_building_name',
                'pickup_apartment_number',
                'dropoff_building_name',
                'dropoff_apartment_number',
            ]);
        });
    }
};
