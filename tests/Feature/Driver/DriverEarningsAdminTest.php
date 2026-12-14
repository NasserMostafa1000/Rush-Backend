<?php

namespace Tests\Feature\Driver;

use App\Data\Models\AppSetting;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverEarningsAdminTest extends TestCase
{
    use RefreshDatabase;

    private function completeApprovedOnlineDriver(string $phone = '971508888101'): User
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => $phone,
            'user_type' => 'driver',
            'name' => 'CaptainEarn',
        ])->assertCreated();

        $driver = User::query()->where('phone', $phone)->firstOrFail();
        Sanctum::actingAs($driver);

        $this->patchJson('/api/v1/driver/profile', [
            'national_id_number' => '784-1990-'.substr($phone, -7).'-1',
            'emergency_contact_name' => 'Sara',
            'emergency_contact_phone' => '971509999101',
        ])->assertOk();

        $this->post('/api/v1/driver/documents', [
            'national_id_front' => UploadedFile::fake()->create('a.jpg', 40, 'image/jpeg'),
            'national_id_back' => UploadedFile::fake()->create('b.jpg', 40, 'image/jpeg'),
            'personal_photo' => UploadedFile::fake()->create('c.jpg', 40, 'image/jpeg'),
            'driving_license_front' => UploadedFile::fake()->create('d.jpg', 40, 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->post('/api/v1/driver/vehicle', [
            'transportation' => 'motorcycle',
            'model' => 'Boxer 150',
            'color' => 'Black',
            'plate_number' => 'E-'.substr($phone, -5),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->postJson('/api/v1/driver/submit')->assertOk();

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/drivers/'.$driver->public_id.'/verify', [
            'status' => 'approved',
        ])->assertOk();

        Sanctum::actingAs($driver);
        $this->patchJson('/api/v1/driver/online', [
            'is_online' => true,
            'latitude' => 25.1,
            'longitude' => 55.2,
        ])->assertOk();

        return $driver->fresh();
    }

    public function test_admin_sets_earnings_per_delivery_and_driver_dashboard_uses_it(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/admin/driver-earnings', [
            'earnings_per_delivery' => 17.5,
        ])->assertOk()
            ->assertJsonPath('driver_earnings.earnings_per_delivery', '17.50');

        $this->assertSame('17.50', AppSetting::getValue('driver.earnings_per_delivery'));

        $driver = $this->completeApprovedOnlineDriver();
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($customer);

        $created = $this->postJson('/api/v1/orders', [
            'service' => 'send a package',
            'payment_method' => 'cash',
            'payer' => 'sender',
            'subtotal' => 25,
            'tip_amount' => 3,
            'details' => [[
                'transportation' => 'motorcycle',
                'delivery_preference' => 'call_on_arrival',
                'delivery_speed' => 'standard',
                'minutes' => 40,
                'pickup_latitude' => 25.1,
                'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11,
                'dropoff_longitude' => 55.21,
                'pickup_address' => 'A',
                'dropoff_address' => 'B',
                'sender_name' => 'A',
                'sender_phone' => '971501111111',
                'receiver_name' => 'B',
                'receiver_phone' => '971502222222',
                'inside_the_package' => 'box',
            ]],
        ])->assertCreated();

        $orderId = $created->json('order.id');

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", [
            'stop_type' => 'pickup', 'latitude' => 25.1001, 'longitude' => 55.2001,
        ])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", [
            'stop_type' => 'dropoff', 'latitude' => 25.1101, 'longitude' => 55.2101,
        ])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/delivered")->assertOk()
            ->assertJsonPath('order.driver_earning_amount', '20.00') // 28 total − 3 tip − 5 commission
            ->assertJsonPath('order.status', 'delivered');

        $this->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('earnings.earnings_per_delivery', '17.50')
            ->assertJsonPath('earnings.delivered_orders', 1)
            ->assertJsonPath('earnings.total_delivery_earnings', '20.00')
            ->assertJsonPath('earnings.total_tips', '3.00')
            ->assertJsonPath('earnings.total_earnings', '23.00');

        $this->assertSame('20.00', (string) Order::query()->where('id', $orderId)->value('driver_earning_amount'));
        $this->assertSame(OrderStatus::DELIVERED, (int) Order::query()->where('id', $orderId)->value('status_id'));
        $this->assertDatabaseHas('driver_profiles', [
            'user_id' => $driver->id,
            'verification_status' => DriverProfile::STATUS_APPROVED,
        ]);
    }
}
