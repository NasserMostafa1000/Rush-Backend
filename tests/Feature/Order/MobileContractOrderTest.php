<?php

namespace Tests\Feature\Order;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Payloads shaped like the Flutter customer app (numeric service ids + details[]).
 */
class MobileContractOrderTest extends TestCase
{
    use RefreshDatabase;

    private function person(): User
    {
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function store(): User
    {
        $user = User::factory()->create(['user_role_id' => UserRole::STORE]);
        Sanctum::actingAs($user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function stop(array $overrides = []): array
    {
        return array_merge([
            'transportation' => 'motorcycle',
            'delivery_speed' => 'standard',
            'delivery_preference' => 'call_on_arrival',
            'pickup_latitude' => 25.2048,
            'pickup_longitude' => 55.2708,
            'dropoff_latitude' => 25.1972,
            'dropoff_longitude' => 55.2744,
            'pickup_address' => 'Marina Walk, Dubai',
            'dropoff_address' => 'Downtown Dubai',
            'sender_name' => 'Ali Sender',
            'sender_phone' => '+971501111111',
            'receiver_name' => 'Sara Receiver',
            'receiver_phone' => '+971502222222',
            'inside_the_package' => 'Documents',
            'pickup_notes' => 'Call downstairs',
            'dropoff_notes' => 'Leave with guard',
        ], $overrides);
    }

    public function test_person_send_package(): void
    {
        $this->person();

        $this->postJson('/api/v1/orders', [
            'service' => 1,
            'subtotal' => 25,
            'total' => 30,
            'tip_amount' => 5,
            'payment_method' => 'cash',
            'payer' => 'sender',
            'pickup_timing' => 'asap',
            'distance_km' => 4.2,
            'estimated_pickup_minutes' => 15,
            'estimated_delivery_minutes' => 40,
            'details' => [$this->stop()],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 1)
            ->assertJsonPath('order.status', 'awaiting_driver');
    }

    public function test_person_receive_package(): void
    {
        $this->person();

        $this->postJson('/api/v1/orders', [
            'service' => 2,
            'subtotal' => 18,
            'total' => 18,
            'payment_method' => 'cash',
            'payer' => 'receiver',
            'details' => [$this->stop(['transportation' => 'car'])],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 2);
    }

    public function test_person_personal_shopping(): void
    {
        $this->person();

        $this->postJson('/api/v1/orders', [
            'service' => 3,
            'subtotal' => 40,
            'total' => 40,
            'payment_method' => 'cash',
            'details' => [$this->stop([
                'store_name' => 'Carrefour Marina',
                'shopping_request' => '2x milk, bread',
                'is_already_paid' => false,
                'expected_order_value' => 35,
                'inside_the_package' => null,
                'sender_name' => 'Carrefour Marina',
                'sender_phone' => '+971502222222',
            ])],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 3)
            ->assertJsonPath('order.details.0.store_name', 'Carrefour Marina');
    }

    public function test_person_request_delivery(): void
    {
        $this->person();

        $this->postJson('/api/v1/orders', [
            'service' => 4,
            'subtotal' => 55,
            'total' => 55,
            'payment_method' => 'cash',
            'details' => [$this->stop(['transportation' => 'car', 'delivery_speed' => 'rush'])],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 4);
    }

    public function test_store_send_package_single(): void
    {
        $this->store();

        $this->postJson('/api/v1/orders', [
            'service' => 1,
            'subtotal' => 22,
            'total' => 22,
            'payment_method' => 'cash',
            'details' => [$this->stop([
                'sender_name' => 'Demo Store',
                'sender_phone' => '+971509998877',
            ])],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 1);
    }

    public function test_store_send_package_multi(): void
    {
        $this->store();

        $this->postJson('/api/v1/orders', [
            'service' => 1,
            'subtotal' => 70,
            'total' => 70,
            'payment_method' => 'cash',
            'details' => [
                $this->stop([
                    'transportation' => 'car',
                    'receiver_name' => 'Customer A',
                    'receiver_phone' => '+971503333333',
                    'inside_the_package' => 'Order A',
                ]),
                $this->stop([
                    'transportation' => 'car',
                    'receiver_name' => 'Customer B',
                    'receiver_phone' => '+971504444444',
                    'inside_the_package' => 'Order B',
                    'dropoff_latitude' => 25.21,
                    'dropoff_longitude' => 55.28,
                ]),
            ],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 1)
            ->assertJsonCount(2, 'order.details');
    }

    public function test_store_receive_package_multi(): void
    {
        $this->store();

        $this->postJson('/api/v1/orders', [
            'service' => 2,
            'subtotal' => 65,
            'total' => 65,
            'payment_method' => 'cash',
            'payer' => 'receiver',
            'details' => [
                $this->stop([
                    'transportation' => 'car',
                    'sender_name' => 'Supplier 1',
                    'sender_phone' => '+971505555555',
                    'receiver_name' => 'Demo Store',
                    'receiver_phone' => '+971509998877',
                ]),
                $this->stop([
                    'transportation' => 'car',
                    'sender_name' => 'Supplier 2',
                    'sender_phone' => '+971506666666',
                    'receiver_name' => 'Demo Store',
                    'receiver_phone' => '+971509998877',
                    'pickup_latitude' => 25.18,
                    'pickup_longitude' => 55.26,
                ]),
            ],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 2)
            ->assertJsonCount(2, 'order.details');
    }

    public function test_catalog_codes_resolve(): void
    {
        $this->person();

        $this->postJson('/api/v1/orders', [
            'service' => 'send_package',
            'subtotal' => 12,
            'total' => 12,
            'payment_method' => 'cash',
            'details' => [$this->stop()],
        ])->assertCreated()
            ->assertJsonPath('order.service_id', 1);
    }
}
