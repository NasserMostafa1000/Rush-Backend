<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestampTz('terms_accepted_at')->nullable()->after('push_notifications_enabled');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('cash_to_collect', 12, 2)->nullable()->after('driver_earning_amount');
            $table->string('cash_settlement_status', 32)->nullable()->after('cash_to_collect'); // pending|settled|not_applicable
            $table->timestampTz('cash_settled_at')->nullable()->after('cash_settlement_status');
            $table->timestampTz('offer_expires_at')->nullable()->after('ordered_at');
            $table->unsignedTinyInteger('offer_notify_count')->default(0)->after('offer_expires_at');
        });

        Schema::create('driver_wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->decimal('balance', 12, 2)->default(0);
            $table->decimal('pending_payout', 12, 2)->default(0);
            $table->timestampsTz();
        });

        Schema::create('driver_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 16); // credit|debit
            $table->string('category', 32); // delivery_earning|tip|payout|adjustment|cod_adjustment
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->string('order_id', 10)->nullable()->index();
            $table->string('reference', 64)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('driver_payout_requests', function (Blueprint $table) {
            $table->string('id', 16)->primary(); // RPO-XXXXXX
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('status', 32)->default('pending')->index(); // pending|approved|rejected|paid
            $table->string('method', 32)->nullable(); // bank|ziina
            $table->text('admin_note')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
        });

        $now = now();
        DB::table('app_settings')->insertOrIgnore([
            [
                'key' => 'order.offer_timeout_minutes',
                'value' => '15',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'order.offer_renotify_minutes',
                'value' => '5',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_payout_requests');
        Schema::dropIfExists('driver_wallet_transactions');
        Schema::dropIfExists('driver_wallets');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'cash_to_collect',
                'cash_settlement_status',
                'cash_settled_at',
                'offer_expires_at',
                'offer_notify_count',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('terms_accepted_at');
        });

        DB::table('app_settings')->whereIn('key', [
            'order.offer_timeout_minutes',
            'order.offer_renotify_minutes',
        ])->delete();
    }
};
