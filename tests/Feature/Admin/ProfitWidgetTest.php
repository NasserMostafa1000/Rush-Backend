<?php

namespace Tests\Feature\Admin;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Widgets\ProfitOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfitWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_net_profit_is_commission_plus_rush_minus_discounts(): void
    {
        $u = User::factory()->create();
        foreach ([[OrderStatus::DELIVERED, 5, 10, 2], [OrderStatus::DELIVERED, 5, 0, 0], [OrderStatus::CANCELLED, 5, 10, 0]] as $i => [$st, $c, $r, $d]) {
            Order::query()->create([
                'id' => 'RSH-PRF00'.$i, 'user_id' => $u->id, 'service_id' => 1, 'status_id' => $st,
                'total' => 50, 'subtotal' => 50, 'app_commission' => $c, 'rush_fee' => $r, 'discount_amount' => $d,
                'payment_method' => 'cash', 'ordered_at' => now('UTC'), 'delivered_at' => now('UTC'),
            ]);
        }
        $t = ProfitOverview::totals();
        $this->assertSame(18.0, $t['net']);
        $this->assertSame(2, $t['orders']);

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web')->get('/admin')->assertOk();
    }
}
