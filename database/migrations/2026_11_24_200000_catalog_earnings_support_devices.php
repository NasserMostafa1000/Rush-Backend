<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Default AED prices — Flutter uses these to compute order totals.
        DB::table('services')->where('id', 1)->update([
            'standard_price' => 15.00,
            'rushing_time_price' => 25.00,
            'updated_at' => now(),
        ]);
        DB::table('services')->where('id', 2)->update([
            'standard_price' => 15.00,
            'rushing_time_price' => 25.00,
            'updated_at' => now(),
        ]);
        DB::table('services')->where('id', 3)->update([
            'standard_price' => 20.00,
            'rushing_time_price' => 35.00,
            'updated_at' => now(),
        ]);
        DB::table('services')->where('id', 4)->update([
            'standard_price' => 30.00,
            'rushing_time_price' => 45.00,
            'updated_at' => now(),
        ]);

        $now = now();
        DB::table('app_settings')->insertOrIgnore([
            [
                'key' => 'driver.earnings_per_delivery',
                'value' => '12.00',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('driver_earning_amount', 12, 2)->nullable()->after('tip_amount');
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->string('id', 16)->primary(); // RST-XXXXXX
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('order_id', 10)->nullable()->index();
            $table->string('issue_type', 64);
            $table->string('subject', 160);
            $table->text('description');
            $table->string('status', 32)->default('open')->index(); // open|in_progress|resolved|closed
            $table->string('attachment_path')->nullable();
            $table->text('admin_note')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'status']);
        });

        Schema::create('user_device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token', 512);
            $table->string('platform', 16)->nullable(); // ios|android|web
            $table->string('device_name', 120)->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'token']);
            $table->index('token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_device_tokens');
        Schema::dropIfExists('support_tickets');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('driver_earning_amount');
        });

        DB::table('app_settings')->where('key', 'driver.earnings_per_delivery')->delete();
    }
};
