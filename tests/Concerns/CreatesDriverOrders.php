<?php

namespace Tests\Concerns;

use App\Data\Models\Order;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;

/**
 * Approved online drivers and cash orders for feature tests.
 */
trait CreatesDriverOrders
{
    private function completeApprovedOnlineDriver(
        string $phone = '971508888001',
        string $transportation = 'motorcycle',
    ): User {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => $phone,
            'user_type' => 'driver',
            'name' => 'Captain',
        ])->assertCreated();

        $driver = User::query()->where('phone', $phone)->firstOrFail();
        Sanctum::actingAs($driver);

        $this->patchJson('/api/v1/driver/profile', [
            'national_id_number' => '784-1990-'.substr($phone, -7).'-1',
            'emergency_contact_name' => 'Sara',
            'emergency_contact_phone' => '971509999001',
        ])->assertOk();

        $this->post('/api/v1/driver/documents', [
            'national_id_front' => UploadedFile::fake()->create('a.jpg', 40, 'image/jpeg'),
            'national_id_back' => UploadedFile::fake()->create('b.jpg', 40, 'image/jpeg'),
            'personal_photo' => UploadedFile::fake()->create('c.jpg', 40, 'image/jpeg'),
            'driving_license_front' => UploadedFile::fake()->create('d.jpg', 40, 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->post('/api/v1/driver/vehicle', [
            'transportation' => $transportation,
            'model' => $transportation === 'car' ? 'Corolla' : 'Boxer 150',
            'color' => 'Black',
            'plate_number' => 'D-'.substr($phone, -5),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->postJson('/api/v1/driver/submit')->assertOk();

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/drivers/'.$driver->public_id.'/verify', [
            'status' => 'approved',
        ])->assertOk();

        Sanctum::actingAs($driver);
        // Place driver near typical test pickup (25.1, 55.2) so H3 disk includes the order.
        $this->patchJson('/api/v1/driver/online', [
            'is_online' => true,
            'latitude' => 25.105,
            'longitude' => 55.205,
        ])->assertOk()
            ->assertJsonPath('driver.is_online', true);

        return $driver->fresh();
    }

    private function createCashOrder(User $customer, string $transportation = 'motorcycle', ?string $service = null, array $extraDetails = [], string $speed = 'standard'): string
    {
        Sanctum::actingAs($customer);
        $details = [[
            'transportation' => $transportation,
            'delivery_speed' => $speed,
            'pickup_latitude' => 25.1,
            'pickup_longitude' => 55.2,
            'dropoff_latitude' => 25.3,
            'dropoff_longitude' => 55.4,
            'sender_name' => 'A',
            'sender_phone' => '971501111111',
            'receiver_name' => 'B',
            'receiver_phone' => '971502222222',
            'inside_the_package' => 'docs',
            'store_name' => 'Store A',
        ]];
        foreach ($extraDetails as $row) {
            $details[] = array_merge([
                'transportation' => $transportation,
                'delivery_speed' => 'standard',
                'pickup_latitude' => 25.102,
                'pickup_longitude' => 55.203,
                'dropoff_latitude' => 25.31,
                'dropoff_longitude' => 55.41,
                'sender_name' => 'A',
                'sender_phone' => '971501111111',
                'receiver_name' => 'B',
                'receiver_phone' => '971502222222',
                'inside_the_package' => 'box',
                'store_name' => 'Store B',
            ], $row);
        }

        $res = $this->postJson('/api/v1/orders', [
            'service' => $service ?? 'send a package',
            'payment_method' => 'cash',
            'payer' => 'sender',
            'pickup_timing' => 'asap',
            'subtotal' => 25,
            'tip_amount' => 5,
            'details' => $details,
        ])->assertCreated()
            ->assertJsonPath('order.status', 'awaiting_driver');

        return $res->json('order.id');
    }

    /** Geofenced arrive near the given stop coords (defaults near test pickup/dropoff). */
    private function arriveAtStop(
        string $orderId,
        string $stopType,
        ?string $detailId = null,
        ?float $lat = null,
        ?float $lng = null,
    ): void {
        $lat ??= $stopType === 'pickup' ? 25.1001 : 25.3001;
        $lng ??= $stopType === 'pickup' ? 55.2001 : 55.4001;
        $payload = [
            'stop_type' => $stopType,
            'latitude' => $lat,
            'longitude' => $lng,
        ];
        if ($detailId !== null) {
            $payload['detail_id'] = $detailId;
        }
        $this->postJson('/api/v1/driver/orders/'.$orderId.'/arrive', $payload)
            ->assertOk();
    }
}
