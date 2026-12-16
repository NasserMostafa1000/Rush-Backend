<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Flat Rush In Minutes surcharge (dashboard); goes to the app, not the driver.
            $table->decimal('rush_fee', 10, 2)->nullable()->after('app_commission');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('rush_fee');
        });
    }
};
