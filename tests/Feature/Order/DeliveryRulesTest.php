<?php

namespace Tests\Feature\Order;

use App\Business\Auth\FirebaseTokenVerifier;
use App\Business\Services\H3Service;
use App\Business\Services\NotificationService;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

/** Delivery code, 5 km search radius, scheduled orders and the driver's real rating. */
class DeliveryRulesTest extends TestCase
{
    use CreatesDriverOrders, RefreshDatabase;

    private function deliverableOrder(): array
    {
        $driver = $this->completeApprovedOnlineDriver();
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $id = $this->createCashOrder($customer);
        Sanctum::actingAs($driver);
        $stops = $this->postJson("/api/v1/driver/orders/{$id}/accept")->json('order.stops');
        $this->arriveAtStop($id, 'pickup', $stops[0]['detail_ids'][0]);
        $this->postJson("/api/v1/driver/orders/{$id}/picked-up", ['detail_id' => $stops[0]['detail_ids'][0]])->assertOk();
        $this->arriveAtStop($id, 'dropoff', $stops[1]['detail_ids'][0]);

        return [$id, $stops[1]['detail_ids'][0], $customer, $driver];
    }

    public function test_drop_off_needs_the_receivers_sms_code(): void
    {
        config(['rush.auth.delivery_code_required' => true, 'rush.auth.phone_otp_demo' => null]);
        // Receiver in the test order: 971502222222.
        $firebase = Mockery::mock(FirebaseTokenVerifier::class);
        $firebase->shouldReceive('verifiedPhone')->with('someone-else')->andReturn('971509999999');
        $firebase->shouldReceive('verifiedPhone')->with('receiver')->andReturn('971502222222');
        $this->app->instance(FirebaseTokenVerifier::class, $firebase);
        [$id, $detail] = $this->deliverableOrder();

        $this->postJson("/api/v1/driver/orders/{$id}/delivered")->assertStatus(426);
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $detail])
            ->assertStatus(422)->assertJsonPath('code', 'delivery_code_required');
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $detail, 'delivery_code' => 'someone-else'])
            ->assertStatus(422)->assertJsonPath('code', 'delivery_code_invalid');
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $detail, 'delivery_code' => 'receiver'])
            ->assertOk()->assertJsonPath('order.status', 'delivered');
    }

    public function test_search_radius_is_five_kilometres(): void
    {
        $h3 = app(H3Service::class);
        $this->assertSame(5000, $h3->radiusMeters());
        // Every point 4.9 km away in any direction is inside the hex disk.
        $disk = array_flip($h3->disk(25.1, 55.2));
        foreach (range(0, 345, 15) as $bearing) {
            $lat = 25.1 + 4900 / 111320 * cos(deg2rad($bearing));
            $lng = 55.2 + 4900 / (111320 * cos(deg2rad(25.1))) * sin(deg2rad($bearing));
            $this->assertArrayHasKey($h3->index($lat, $lng), $disk, "bearing {$bearing}");
        }

        $near = $this->completeApprovedOnlineDriver('971508888001');
        $far = $this->completeApprovedOnlineDriver('971508888002');
        Sanctum::actingAs($near);
        $this->patchJson('/api/v1/auth/location', ['latitude' => 25.1 + 4.5 / 111.32, 'longitude' => 55.2])->assertOk();
        Sanctum::actingAs($far);
        $this->patchJson('/api/v1/auth/location', ['latitude' => 25.1 + 5.6 / 111.32, 'longitude' => 55.2])->assertOk();

        $id = $this->createCashOrder(User::factory()->create());
        $this->assertSame(1, app(NotificationService::class)->notifyApprovedDriversNewOrder(Order::query()->findOrFail($id)));
        Sanctum::actingAs($near);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(1, 'orders');
        Sanctum::actingAs($far);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(0, 'orders');
    }

    public function test_scheduled_order_reaches_drivers_shortly_before_its_time(): void
    {
        $driver = $this->completeApprovedOnlineDriver();
        Sanctum::actingAs(User::factory()->create());
        $id = $this->postJson('/api/v1/orders', [
            'service' => 'send a package', 'payment_method' => 'cash', 'subtotal' => 25,
            'pickup_timing' => 'scheduled', 'scheduled_pickup_at' => now('UTC')->addHours(3)->toIso8601String(),
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_speed' => 'standard',
                'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2, 'dropoff_latitude' => 25.3, 'dropoff_longitude' => 55.4,
                'sender_name' => 'A', 'sender_phone' => '971501111111', 'receiver_name' => 'B', 'receiver_phone' => '971502222222',
                'inside_the_package' => 'docs',
            ]],
        ])->assertCreated()->json('order.id');

        Sanctum::actingAs($driver);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(0, 'orders');
        $this->artisan('rush:process-awaiting-driver-offers')->assertSuccessful();
        $this->assertSame(OrderStatus::AWAITING_DRIVER, (int) Order::query()->findOrFail($id)->status_id, 'Not expired while waiting.');
        $this->assertSame(0, (int) Order::query()->findOrFail($id)->offer_notify_count);

        $this->travel(2)->hours();
        $this->travel(35)->minutes();
        $this->artisan('rush:process-awaiting-driver-offers')->assertSuccessful();
        $this->assertSame(1, (int) Order::query()->findOrFail($id)->offer_notify_count);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(1, 'orders');
    }

    public function test_customer_sees_the_drivers_real_rating(): void
    {
        [$id, $detail, $customer, $driver] = $this->deliverableOrder();
        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/orders/{$id}")->assertJsonPath('order.driver.rating', null)->assertJsonPath('order.driver.ratings_count', 0);

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $detail])->assertOk();
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$id}/rate", ['rating' => 4])->assertOk();
        $this->getJson("/api/v1/orders/{$id}")->assertJsonPath('order.driver.rating', 4)->assertJsonPath('order.driver.ratings_count', 1);
    }
}
