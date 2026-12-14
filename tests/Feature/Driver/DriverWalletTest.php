<?php

namespace Tests\Feature\Driver;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverWalletTest extends TestCase
{
    use RefreshDatabase;

    private function completeApprovedOnlineDriver(string $phone = '971508888201'): User
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => $phone,
            'user_type' => 'driver',
            'name' => 'WalletCaptain',
        ])->assertCreated();

        $driver = User::query()->where('phone', $phone)->firstOrFail();
        Sanctum::actingAs($driver);

        $this->patchJson('/api/v1/driver/profile', [
            'national_id_number' => '784-1990-'.substr($phone, -7).'-1',
            'emergency_contact_name' => 'Sara',
            'emergency_contact_phone' => '971509999201',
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
            'plate_number' => 'W-'.substr($phone, -5),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->postJson('/api/v1/driver/submit')->assertOk();

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/drivers/'.$driver->public_id.'/verify', ['status' => 'approved'])->assertOk();
        $this->putJson('/api/v1/admin/driver-earnings', ['earnings_per_delivery' => 10])->assertOk();

        Sanctum::actingAs($driver);
        $this->patchJson('/api/v1/driver/online', [
            'is_online' => true,
            'latitude' => 25.1,
            'longitude' => 55.2,
        ])->assertOk();

        return $driver->fresh();
    }

    public function test_cash_delivery_debits_app_commission_and_online_credits_net(): void
    {
        $driver = $this->completeApprovedOnlineDriver();
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($customer);

        $orderId = $this->postJson('/api/v1/orders', [
            'service' => 'send a package',
            'payment_method' => 'cash',
            'payer' => 'sender',
            'subtotal' => 25,
            'tip_amount' => 2,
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
        ])->assertCreated()->json('order.id');

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", [
            'stop_type' => 'pickup', 'latitude' => 25.1001, 'longitude' => 55.2001,
        ])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", [
            'stop_type' => 'dropoff', 'latitude' => 25.1101, 'longitude' => 55.2101,
        ])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/delivered")->assertOk();

        $this->getJson('/api/v1/driver/wallet')
            ->assertOk()
            ->assertJsonPath('wallet.balance', '-5.00'); // cash: driver keeps 27, owes 5 commission

        $this->getJson('/api/v1/driver/cod')
            ->assertOk()
            ->assertJsonPath('cod.pending_orders', 0);

        $this->postJson('/api/v1/driver/wallet/payouts', ['amount' => 5, 'method' => 'bank'])
            ->assertStatus(422);

        $order = \App\Data\Models\Order::query()->findOrFail($orderId);
        $order->forceFill(['payment_method' => 'card'])->save();
        app(\App\Business\Services\DriverWalletService::class)->creditDelivery($driver, $order->fresh());
        $this->getJson('/api/v1/driver/wallet')->assertOk()
            ->assertJsonPath('wallet.balance', '17.00'); // -5 + (27 − 5)
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$orderId}/receipt")
            ->assertOk()
            ->assertJsonPath('receipt.order_id', $orderId);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/auth/terms/accept')
            ->assertOk()
            ->assertJsonPath('user.terms_accepted_at', fn ($v) => is_string($v) && $v !== '');
    }

    public function test_receiver_payer_marks_one_collecting_dropoff(): void
    {
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($customer);
        $row = fn (string $name, bool $collect) => [
            'transportation' => 'motorcycle', 'delivery_preference' => 'ring_the_bell',
            'delivery_speed' => 'standard', 'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
            'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21, 'pickup_address' => 'A',
            'dropoff_address' => $name, 'sender_name' => 'A', 'sender_phone' => '971501111111',
            'receiver_name' => $name, 'receiver_phone' => '971502222222', 'collect_payment' => $collect, 'inside_the_package' => 'box',
        ];
        $details = $this->postJson('/api/v1/orders', [
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'receiver',
            'subtotal' => 20, 'details' => [$row('R1', false), $row('R2', true), $row('R3', true)],
        ]);
        $details = $details->assertCreated()->json('order.details');

        $this->assertSame([false, true, false], array_map(fn ($d) => $d['collect_payment'], $details));
    }

    public function test_goods_collected_from_receiver_moves_to_sender_wallet(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888301');
        $sender = User::factory()->create(['user_role_id' => UserRole::STORE]);
        Sanctum::actingAs($sender);
        $orderId = $this->postJson('/api/v1/orders', [
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'receiver',
            'subtotal' => 20,
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_preference' => 'ring_the_bell',
                'delivery_speed' => 'standard', 'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21, 'pickup_address' => 'A',
                'dropoff_address' => 'B', 'sender_name' => 'Shop', 'sender_phone' => '971501111111',
                'receiver_name' => 'R', 'receiver_phone' => '971502222222', 'inside_the_package' => 'shoes',
                'collect_payment' => true, 'collect_amount' => 150,
            ]],
        ])->assertCreated()->assertJsonPath('order.details.0.collect_amount', '150.00')->json('order.id');

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", ['stop_type' => 'pickup', 'latitude' => 25.1001, 'longitude' => 55.2001])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", ['stop_type' => 'dropoff', 'latitude' => 25.1101, 'longitude' => 55.2101])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/delivered")->assertOk();

        // Driver kept 20 shipping + 150 goods in cash: owes 5 commission + 150 goods.
        $this->getJson('/api/v1/driver/wallet')->assertOk()->assertJsonPath('wallet.balance', '-155.00');

        Sanctum::actingAs($sender);
        $this->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('wallet.balance', '150.00');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.wallet_balance', '150.00');
    }

    public function test_goods_are_collected_even_when_sender_pays_shipping(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888302');
        $sender = User::factory()->create(['user_role_id' => UserRole::STORE]);
        Sanctum::actingAs($sender);
        $orderId = $this->postJson('/api/v1/orders', [
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'sender',
            'subtotal' => 20,
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_preference' => 'ring_the_bell',
                'delivery_speed' => 'standard', 'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21, 'pickup_address' => 'A',
                'dropoff_address' => 'B', 'sender_name' => 'Shop', 'sender_phone' => '971501111111',
                'receiver_name' => 'R', 'receiver_phone' => '971502222222', 'inside_the_package' => 'shoes',
                'collect_amount' => 150,
            ]],
        ])->assertCreated()
            ->assertJsonPath('order.details.0.collect_payment', false)
            ->assertJsonPath('order.details.0.collect_amount', '150.00')
            ->json('order.id');

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", ['stop_type' => 'pickup', 'latitude' => 25.1001, 'longitude' => 55.2001])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", ['stop_type' => 'dropoff', 'latitude' => 25.1101, 'longitude' => 55.2101])->assertOk();
        $this->postJson("/api/v1/driver/orders/{$orderId}/delivered")->assertOk();

        // Sender paid 20 shipping in cash at pickup, receiver paid 150 goods.
        $this->getJson('/api/v1/driver/wallet')->assertOk()->assertJsonPath('wallet.balance', '-155.00');
        Sanctum::actingAs($sender);
        $this->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('wallet.balance', '150.00');
    }
}
