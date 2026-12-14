<?php

namespace Tests\Feature\Order;

use App\Data\Models\AppSetting;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Dashboard minimum order fee is added on top of the km price. */
class MinOrderFeeTest extends TestCase
{
    use RefreshDatabase;

    private function create(array $extra = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs(User::factory()->create(['user_role_id' => UserRole::PERSONAL]));

        return $this->postJson('/api/v1/orders', array_merge([
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'sender',
            'subtotal' => 25,
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_speed' => 'standard',
                'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21,
                'sender_name' => 'A', 'sender_phone' => '971501111111',
                'receiver_name' => 'B', 'receiver_phone' => '971502222222',
                'inside_the_package' => 'docs',
            ]],
        ], $extra));
    }

    public function test_catalog_exposes_the_fees(): void
    {
        AppSetting::setValue('order.min_order_fee', '20');
        $this->getJson('/api/v1/services')->assertOk()
            ->assertJsonPath('services.0.min_order_fee', '20');
    }

    public function test_server_adds_the_fee_for_apps_that_do_not_send_it(): void
    {
        AppSetting::setValue('order.min_order_fee', '20');
        $this->create()->assertCreated()
            ->assertJsonPath('order.subtotal', '45.00')
            ->assertJsonPath('order.pricing_breakdown.base_fee', 20);
    }

    public function test_fee_already_in_the_app_subtotal_is_not_added_twice(): void
    {
        AppSetting::setValue('order.min_order_fee', '20');
        $this->create(['subtotal' => 45, 'base_fee' => 20])->assertCreated()
            ->assertJsonPath('order.subtotal', '45.00');
    }
}
