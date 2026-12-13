<?php

namespace Tests\Feature\Driver;

use App\Business\Support\TripRules;
use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\Service;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

class TripRulesTest extends TestCase
{
    use CreatesDriverOrders;
    use RefreshDatabase;

    public function test_offer_radius_expands_every_thirty_seconds(): void
    {
        AppSetting::setValue('order.offer_expand_interval_seconds', '30');
        AppSetting::setValue('order.offer_expand_step_meters', '5000');

        $near = $this->completeApprovedOnlineDriver('971508888301');
        $mid = $this->completeApprovedOnlineDriver('971508888302');
        Sanctum::actingAs($mid);
        // ~7 km north of pickup — outside 5 km, inside 10 km.
        $this->patchJson('/api/v1/driver/online', [
            'is_online' => true,
            'latitude' => 25.1 + 7.0 / 111.32,
            'longitude' => 55.2,
        ])->assertOk();

        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);
        $order = Order::query()->findOrFail($orderId);
        $this->assertSame(5000, (int) $order->offer_search_radius_m);

        Sanctum::actingAs($mid);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(0, 'orders');
        Sanctum::actingAs($near);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(1, 'orders');

        $this->travel(31)->seconds();
        $this->artisan('rush:process-awaiting-driver-offers')->assertSuccessful();

        $order->refresh();
        $this->assertSame(10000, (int) $order->offer_search_radius_m);

        Sanctum::actingAs($mid);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(1, 'orders');

        $this->travel(31)->seconds();
        $this->artisan('rush:process-awaiting-driver-offers')->assertSuccessful();
        $this->assertSame(15000, (int) $order->fresh()->offer_search_radius_m);
    }

    public function test_arrive_rejects_when_too_far_and_gates_pickup(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888311');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();

        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")
            ->assertStatus(422)
            ->assertJsonPath('code', 'not_arrived');

        $this->postJson("/api/v1/driver/orders/{$orderId}/arrive", [
            'stop_type' => 'pickup',
            'latitude' => 25.2,
            'longitude' => 55.3,
        ])->assertStatus(422)->assertJsonPath('code', 'too_far_from_stop');

        $this->arriveAtStop($orderId, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")
            ->assertOk()
            ->assertJsonPath('order.status', 'picked_up');
    }

    public function test_driver_cancel_after_dropoff_wait_charges_return_fee(): void
    {
        AppSetting::setValue('order.dropoff_wait_minutes', '15');
        $driver = $this->completeApprovedOnlineDriver('971508888321');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->arriveAtStop($orderId, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();
        $this->arriveAtStop($orderId, 'dropoff');

        $this->postJson("/api/v1/driver/orders/{$orderId}/cancel", [
            'latitude' => 25.3001,
            'longitude' => 55.4001,
            'reason' => 'No answer',
        ])->assertStatus(422)->assertJsonPath('code', 'wait_not_elapsed');

        $this->travel(16)->minutes();

        $res = $this->postJson("/api/v1/driver/orders/{$orderId}/cancel", [
            'latitude' => 25.3001,
            'longitude' => 55.4001,
            'reason' => 'No answer',
        ])->assertOk()
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.cancelled_by', 'driver');

        $this->assertGreaterThan(0, (float) $res->json('cancellation_fee.cancellation_fee_total'));
        $this->assertSame(TripRules::appCommission(), (float) $res->json('cancellation_fee.app_commission'));
    }

    public function test_recipient_can_change_dropoff_only_after_driver_arrived(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888331');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);
        $service = Service::query()->findOrFail(
            Order::query()->findOrFail($orderId)->service_id
        );
        $perKm = (float) ($service->standard_price ?? 0);

        Sanctum::actingAs($customer);
        $this->patchJson("/api/v1/orders/{$orderId}/dropoff", [
            'dropoff_latitude' => 25.35,
            'dropoff_longitude' => 55.45,
            'dropoff_address' => 'New place',
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_status');

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->arriveAtStop($orderId, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();

        Sanctum::actingAs($customer);
        $this->patchJson("/api/v1/orders/{$orderId}/dropoff", [
            'dropoff_latitude' => 25.35,
            'dropoff_longitude' => 55.45,
        ])->assertStatus(422)->assertJsonPath('code', 'driver_not_arrived');

        Sanctum::actingAs($driver);
        $this->arriveAtStop($orderId, 'dropoff');

        Sanctum::actingAs($customer);
        $res = $this->patchJson("/api/v1/orders/{$orderId}/dropoff", [
            'dropoff_latitude' => 25.35,
            'dropoff_longitude' => 55.45,
            'dropoff_address' => 'New place',
        ])->assertOk();

        $this->assertTrue((float) $res->json('location_change.extra_km') > 0);
        if ($perKm > 0) {
            $this->assertGreaterThan(0, (float) $res->json('location_change.location_change_fee'));
        }
        $this->assertSame('25.3500000', (string) Order::query()->findOrFail($orderId)->details->first()->dropoff_latitude);
        $this->assertNull(Order::query()->findOrFail($orderId)->details->first()->dropoff_arrived_at);
        $this->assertSame(OrderStatus::PICKED_UP, (int) Order::query()->findOrFail($orderId)->status_id);
    }
}
