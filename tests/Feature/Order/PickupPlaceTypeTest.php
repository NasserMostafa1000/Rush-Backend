<?php

namespace Tests\Feature\Order;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Pickup page: home/work, unit number, building, notes and sender are kept. */
class PickupPlaceTypeTest extends TestCase
{
    use RefreshDatabase;

    private function create(array $detail): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs(User::factory()->create(['user_role_id' => UserRole::PERSONAL]));

        return $this->postJson('/api/v1/orders', [
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'sender',
            'subtotal' => 25,
            'details' => [array_merge([
                'transportation' => 'motorcycle', 'delivery_speed' => 'standard',
                'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21,
                'sender_name' => 'Mohamed Ahmed', 'sender_phone' => '971501111111',
                'receiver_name' => 'B', 'receiver_phone' => '971502222222',
                'inside_the_package' => 'docs',
            ], $detail)],
        ]);
    }

    public function test_work_pickup_keeps_office_building_and_notes(): void
    {
        $this->create([
            'pickup_place_type' => 'work',
            'pickup_apartment_number' => 'Office 1204',
            'pickup_building_name' => 'Marina Plaza',
            'pickup_notes' => 'Call on arrival. Hand over at reception.',
        ])->assertCreated()
            ->assertJsonPath('order.details.0.pickup_place_type', 'work')
            ->assertJsonPath('order.details.0.pickup_apartment_number', 'Office 1204')
            ->assertJsonPath('order.details.0.pickup_building_name', 'Marina Plaza')
            ->assertJsonPath('order.details.0.pickup_notes', 'Call on arrival. Hand over at reception.')
            ->assertJsonPath('order.details.0.sender_name', 'Mohamed Ahmed');
    }

    public function test_unknown_place_type_is_rejected(): void
    {
        $this->create(['pickup_place_type' => 'castle'])->assertStatus(422);
    }
}
