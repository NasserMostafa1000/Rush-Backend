<?php

namespace Tests\Feature\Order;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\Payment;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpireUnpaidOrdersTest extends TestCase
{
    use RefreshDatabase;

    private function order(int $minutesAgo, int $status = OrderStatus::PENDING_PAYMENT, string $method = 'card'): Order
    {
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $order = Order::query()->create([
            'id' => 'RSH-EXP'.random_int(100, 999),
            'user_id' => $user->id,
            'service_id' => 1,
            'status_id' => $status,
            'total' => 30,
            'subtotal' => 30,
            'payment_method' => $method,
            'ordered_at' => now('UTC')->subMinutes($minutesAgo),
        ]);
        Payment::query()->create([
            'public_id' => (string) Str::ulid(),
            'order_id' => $order->id,
            'user_id' => $user->id,
            'provider' => 'stripe',
            'method' => $method,
            'status' => 'requires_action',
            'amount' => 30,
            'currency' => 'aed',
            'stripe_payment_intent_id' => 'pi_fake_'.uniqid(),
        ]);

        return $order;
    }

    public function test_unpaid_card_order_is_cancelled_after_30_minutes(): void
    {
        $old = $this->order(31);
        $fresh = $this->order(10);

        $this->artisan('rush:expire-unpaid-orders')->assertSuccessful();

        $old->refresh();
        $this->assertSame(OrderStatus::CANCELLED, (int) $old->status_id);
        $this->assertSame('system', $old->cancelled_by);
        $this->assertSame(OrderStatus::PENDING_PAYMENT, (int) $fresh->refresh()->status_id);
    }

    public function test_cash_or_paid_orders_are_left_alone(): void
    {
        $cash = $this->order(60, OrderStatus::AWAITING_DRIVER, 'cash');

        $this->artisan('rush:expire-unpaid-orders')->assertSuccessful();

        $this->assertSame(OrderStatus::AWAITING_DRIVER, (int) $cash->refresh()->status_id);
    }
}
