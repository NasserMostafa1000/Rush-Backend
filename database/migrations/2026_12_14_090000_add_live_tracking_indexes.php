<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the live-tracking hot paths (no data or behaviour change):
 * - every GPS ping looks up the driver's active orders (driver_id + status_id);
 * - drivers' offer/active lists filter by status then driver;
 * - the driver rating aggregate reads only rated orders of one driver.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS orders_driver_id_status_id_index ON orders (driver_id, status_id)');
            DB::statement('CREATE INDEX IF NOT EXISTS orders_status_id_driver_id_index ON orders (status_id, driver_id)');
            DB::statement('CREATE INDEX IF NOT EXISTS orders_driver_rated_index ON orders (driver_id) INCLUDE (rating) WHERE rating IS NOT NULL');

            return;
        }

        Schema::table('orders', function ($table) {
            $table->index(['driver_id', 'status_id'], 'orders_driver_id_status_id_index');
            $table->index(['status_id', 'driver_id'], 'orders_status_id_driver_id_index');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS orders_driver_rated_index');
            DB::statement('DROP INDEX IF EXISTS orders_status_id_driver_id_index');
            DB::statement('DROP INDEX IF EXISTS orders_driver_id_status_id_index');

            return;
        }

        Schema::table('orders', function ($table) {
            $table->dropIndex('orders_status_id_driver_id_index');
            $table->dropIndex('orders_driver_id_status_id_index');
        });
    }
};
