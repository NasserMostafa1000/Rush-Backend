<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_transportations', function (Blueprint $table) {
            $table->decimal('surcharge_price', 12, 2)->default(0)->after('label');
        });

        // AED vehicle surcharges used by Flutter to build order totals.
        DB::table('service_transportations')->where('code', 'car')->update([
            'surcharge_price' => 5.00,
            'updated_at' => now(),
        ]);
        DB::table('service_transportations')->where('code', 'motorcycle')->update([
            'surcharge_price' => 0.00,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('service_transportations', function (Blueprint $table) {
            $table->dropColumn('surcharge_price');
        });
    }
};
