<?php

namespace Tests\Feature\Driver;

use App\Data\Models\AppNotification;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

class DriverOrdersTest extends TestCase
{
    use CreatesDriverOrders;
    use RefreshDatabase;

    public function test_new_awaiting_driver_order_notifies_nearby_drivers_only_via_h3(): void
    {
        // Nearby (~same Dubai area as order pickup 25.1/55.2)
        $nearby = $this->completeApprovedOnlineDriver('971508888010');
        $this->assertNotNull($nearby->h3_index);

        // Far away (Cairo) — must not be notified
        $far = $this->completeApprovedOnlineDriver('971508888011');
        Sanctum::actingAs($far);
        $this->patchJson('/api/v1/driver/online', [
            'is_online' => true,
            'latitude' => 30.0444,
            'longitude' => 31.2357,
        ])->assertOk();
        $far = $far->fresh();
        $this->assertNotNull($far->h3_index);
        $this->assertNotSame($nearby->h3_index, $far->h3_index);

        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        $this->assertTrue(
            AppNotification::query()
                ->where('user_id', $nearby->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->exists()
        );
        $this->assertFalse(
            AppNotification::query()
                ->where('user_id', $far->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->exists()
        );
    }

    public function test_login_persists_driver_location_and_h3_index(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => '971508888040',
            'user_type' => 'driver',
            'name' => 'LocDriver',
            'latitude' => 25.2048,
            'longitude' => 55.2708,
        ])->assertCreated()
            ->assertJsonPath('user.location.latitude', '25.2048000');

        $driver = User::query()->where('phone', '971508888040')->firstOrFail();
        $this->assertNotNull($driver->h3_index);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'phone',
            'phone' => '971508888040',
            'latitude' => 25.21,
            'longitude' => 55.28,
        ])->assertOk()
            ->assertJsonPath('user.location.latitude', '25.2100000');

        $driver = $driver->fresh();
        $this->assertSame('25.2100000', (string) $driver->latitude);
        $this->assertNotNull($driver->h3_index);

        Sanctum::actingAs($driver);
        $this->patchJson('/api/v1/auth/location', [
            'latitude' => 25.22,
            'longitude' => 55.29,
        ])->assertOk()
            ->assertJsonPath('location.latitude', '25.2200000')
            ->assertJsonStructure(['location' => ['latitude', 'longitude', 'h3_index', 'location_updated_at']]);
    }

    public function test_driver_can_accept_pickup_and_deliver_order(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888020');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($driver);

        $this->getJson('/api/v1/driver/orders/available')
            ->assertOk()
            ->assertJsonFragment(['id' => $orderId]);

        $this->postJson('/api/v1/driver/orders/'.$orderId.'/accept')
            ->assertOk()
            ->assertJsonPath('order.status', 'driver_assigned')
            ->assertJsonPath('order.driver_id', $driver->public_id);

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'driver_id' => $driver->id,
            'status_id' => OrderStatus::DRIVER_ASSIGNED,
        ]);

        // Second driver cannot accept same order.
        $driver2 = $this->completeApprovedOnlineDriver('971508888021');
        Sanctum::actingAs($driver2);
        $this->postJson('/api/v1/driver/orders/'.$orderId.'/accept')
            ->assertStatus(409)
            ->assertJsonPath('code', 'order_unavailable');

        Sanctum::actingAs($driver);
        $this->arriveAtStop($orderId, 'pickup');
        $this->postJson('/api/v1/driver/orders/'.$orderId.'/picked-up')
            ->assertOk()
            ->assertJsonPath('order.status', 'picked_up');

        $this->arriveAtStop($orderId, 'dropoff');
        $this->post('/api/v1/driver/orders/'.$orderId.'/delivered', [
            'proof_image' => UploadedFile::fake()->create('proof.jpg', 50, 'image/jpeg'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('order.status', 'delivered');

        $this->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('earnings.delivered_orders', 1)
            ->assertJsonPath('earnings.total_tips', '5.00');

        $this->assertNotNull(Order::query()->where('id', $orderId)->value('delivery_proof_path'));
    }

    public function test_cannot_go_online_unless_approved(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => '971508888030',
            'user_type' => 'driver',
            'name' => 'Newbie',
        ])->assertCreated();

        $driver = User::query()->where('phone', '971508888030')->firstOrFail();
        Sanctum::actingAs($driver);

        $this->patchJson('/api/v1/driver/online', ['is_online' => true])
            ->assertStatus(422)
            ->assertJsonPath('code', 'driver_not_verified');

        $this->assertDatabaseHas('driver_profiles', [
            'user_id' => $driver->id,
            'verification_status' => DriverProfile::STATUS_INCOMPLETE,
            'is_online' => false,
        ]);
    }

    public function test_notifies_only_matching_vehicle_type_not_all_nearby_drivers(): void
    {
        $moto = $this->completeApprovedOnlineDriver('971508888050', 'motorcycle');
        $car = $this->completeApprovedOnlineDriver('971508888051', 'car');

        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer, 'motorcycle');

        $this->assertTrue(
            AppNotification::query()
                ->where('user_id', $moto->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->exists()
        );
        $this->assertFalse(
            AppNotification::query()
                ->where('user_id', $car->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->exists()
        );
    }

    public function test_inactive_offline_driver_does_not_receive_h3_order_offers(): void
    {
        $active = $this->completeApprovedOnlineDriver('971508888070');
        $inactive = $this->completeApprovedOnlineDriver('971508888071');

        // Figma Active toggle OFF — must not receive nearby offers.
        Sanctum::actingAs($inactive);
        $this->patchJson('/api/v1/driver/online', [
            'is_online' => false,
        ])->assertOk()
            ->assertJsonPath('driver.is_online', false);

        $this->assertDatabaseHas('driver_profiles', [
            'user_id' => $inactive->id,
            'is_online' => false,
        ]);

        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        $this->assertTrue(
            AppNotification::query()
                ->where('user_id', $active->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->exists()
        );
        $this->assertFalse(
            AppNotification::query()
                ->where('user_id', $inactive->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->exists()
        );

        // Offline captain also cannot list available offers.
        Sanctum::actingAs($inactive);
        $this->getJson('/api/v1/driver/orders/available')
            ->assertStatus(422)
            ->assertJsonPath('code', 'driver_offline');
    }

    public function test_driver_can_reject_offer_and_it_stays_available_for_others(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888060');
        $other = $this->completeApprovedOnlineDriver('971508888061');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($driver);
        $this->getJson('/api/v1/driver/orders/'.$orderId)
            ->assertOk()
            ->assertJsonPath('order.status', 'awaiting_driver')
            ->assertJsonStructure(['order' => ['details']]);

        $this->postJson('/api/v1/driver/orders/'.$orderId.'/reject')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->getJson('/api/v1/driver/orders/available')
            ->assertOk()
            ->assertJsonMissing(['id' => $orderId]);

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/driver/orders/available')
            ->assertOk()
            ->assertJsonFragment(['id' => $orderId]);

        $this->postJson('/api/v1/driver/orders/'.$orderId.'/accept')
            ->assertOk()
            ->assertJsonPath('order.status', 'driver_assigned');
    }

    public function test_multi_store_request_delivery_notifies_and_accepts_as_one_order(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888070');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer, 'motorcycle', 'request delivery', [
            ['store_name' => 'Store B'],
        ]);

        $this->assertTrue(
            AppNotification::query()
                ->where('user_id', $driver->id)
                ->where('data->type', 'new_order_offer')
                ->where('data->order_id', $orderId)
                ->where('data->details_count', 2)
                ->exists()
        );

        Sanctum::actingAs($driver);
        $this->getJson('/api/v1/driver/orders/'.$orderId)
            ->assertOk()
            ->assertJsonPath('order.status', 'awaiting_driver')
            ->assertJsonCount(2, 'order.details');

        $this->postJson('/api/v1/driver/orders/'.$orderId.'/accept')
            ->assertOk()
            ->assertJsonPath('order.status', 'driver_assigned')
            ->assertJsonCount(2, 'order.details');
    }
}
