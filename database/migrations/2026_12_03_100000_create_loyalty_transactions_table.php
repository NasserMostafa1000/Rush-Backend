<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_transactions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 32);
            $table->integer('points');
            $table->unsignedInteger('balance_after');
            $table->string('order_id', 10)->nullable()->index();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });

        // Set once an invitee has completed enough orders; `invite_reward_granted`
        // then marks the invite as already used towards a reward.
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('invite_qualified_at')->nullable();
        });

        $now = now('UTC');

        // New rule: every invited friend completes 3 orders. Keeps a custom admin value.
        DB::table('app_settings')
            ->where('key', 'loyalty.min_completed_orders_for_invite')
            ->where('value', '1')
            ->update(['value' => '3', 'updated_at' => $now]);

        // Opening balances keep the history consistent with existing points.
        DB::table('users')->where('loyalty_points', '>', 0)->orderBy('id')
            ->chunkById(200, function ($users) use ($now) {
                DB::table('loyalty_transactions')->insert($users->map(fn ($u) => [
                    'public_id' => (string) Str::ulid(),
                    'user_id' => $u->id,
                    'type' => 'opening_balance',
                    'points' => $u->loyalty_points,
                    'balance_after' => $u->loyalty_points,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('invite_qualified_at'));
        Schema::dropIfExists('loyalty_transactions');
    }
};
