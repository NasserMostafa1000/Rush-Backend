<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saved_addresses', function (Blueprint $table) {
            $table->string('building_name', 120)->nullable()->after('address');
            $table->string('apartment_number', 40)->nullable()->after('building_name');
        });
    }

    public function down(): void
    {
        Schema::table('saved_addresses', function (Blueprint $table) {
            $table->dropColumn(['building_name', 'apartment_number']);
        });
    }
};
