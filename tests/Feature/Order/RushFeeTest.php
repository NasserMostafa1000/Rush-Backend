<?php

namespace Tests\Feature\Order;

use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Rush In Minutes is a flat dashboard fee kept by the app and deducted from the driver. */
class RushFeeTest extends TestCase
{
    use RefreshDatabase;

    private function create(string $speed, array $extra = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs(User::factory()->create(['user_role_id' => UserRole::PERSONAL]));

        return $this->postJson('/api/v1/orders', array_merge([
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'sender',
            'subtotal' => 25, 'app_commission' => 5,
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_speed' => $speed,
                'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21,
                'sender_name' => 'A', 'sender_phone' => '971501111111',
                'receiver_name' => 'B', 'receiver_phone' => '971502222222',
                'inside_the_package' => 'docs',
            ]],
        ], $extra));
    }

    public function test_rush_order_adds_the_fee_and_driver_net_excludes_it(): void
    {
        AppSetting::setValue('order.min_order_fee', '0');
        AppSetting::setValue('order.rush_fee_aed', '10');
        $base = (float) $this->create('standard')->json('order.subtotal');
        $res = $this->create('rush')->assertCreated();
        $this->assertEqualsWithDelta($base + 10, (float) $res->json('order.subtotal'), 0.001);
        $res
            ->assertJsonPath('order.rush_fee', '10.00')
            ->assertJsonPath('order.expected_driver_earning', (string) round($base + 10 - 5 - 10, 2));
    }

    public function test_fee_already_in_the_app_subtotal_is_not_added_twice(): void
    {
        AppSetting::setValue('order.min_order_fee', '0');
        AppSetting::setValue('order.rush_fee_aed', '10');
        $a = (float) $this->create('rush')->json('order.subtotal');
        $b = (float) $this->create('rush', ['subtotal' => 35, 'rush_fee' => 10])->json('order.subtotal');
        $this->assertEqualsWithDelta($a, $b, 0.001);
    }

    public function test_standard_order_has_no_rush_fee(): void
    {
        AppSetting::setValue('order.min_order_fee', '0');
        AppSetting::setValue('order.rush_fee_aed', '10');
        $plain = (float) $this->create('standard')->json('order.subtotal');
        $res = $this->create('standard', ['subtotal' => 35, 'rush_fee' => 10])->assertCreated();
        $this->assertEqualsWithDelta($plain, (float) $res->json('order.subtotal'), 0.001);
        $res
            ->assertJsonPath('order.rush_fee', '0.00');
        $this->assertSame('0.00', (string) Order::query()->latest('created_at')->first()->rush_fee);
    }
}
