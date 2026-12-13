<?php

namespace Tests\Feature\Order;

use App\Business\Services\H3Service;
use App\Business\Services\NotificationService;
use App\Data\Models\AppNotification;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Events\DriverOrderOfferClosed;
use App\Jobs\DismissOfferPushJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

/** From the customer's request to the delivery message, as both apps see it. */
class OrderJourneyTest extends TestCase
{
    use CreatesDriverOrders, RefreshDatabase;

    private function customer(): User
    {
        return User::factory()->create(['user_role_id' => UserRole::STORE, 'name' => 'Noor Store', 'phone' => '971501234567']);
    }

    private function offers(User $driver): int
    {
        return AppNotification::query()->where('user_id', $driver->id)->where('data->type', 'new_order_offer')->count();
    }

    private function tracking(User $customer, string $id): array
    {
        Sanctum::actingAs($customer);

        return $this->getJson("/api/v1/orders/{$id}/tracking")->assertOk()->json('tracking');
    }

    public function test_hex_disk_is_complete_and_the_same_from_both_sides(): void
    {
        $h3 = app(H3Service::class);
        $disk = $h3->disk(25.1, 55.2, 2);

        $this->assertCount(19, $disk);
        $this->assertCount(7, $h3->disk(24.45, 54.37, 1));
        // A driver in any of these cells also sees the pickup cell from their side.
        $this->assertContains($h3->index(25.1, 55.2), $h3->disk(25.105, 55.205, 2));
        $this->assertContains($h3->index(25.105, 55.205), $disk);
    }

    public function test_accepting_removes_the_offer_from_other_drivers_and_names_the_driver(): void
    {
        $winner = $this->completeApprovedOnlineDriver('971508888001');
        $loser = $this->completeApprovedOnlineDriver('971508888002');
        $car = $this->completeApprovedOnlineDriver('971508888003', 'car');
        $customer = $this->customer();
        $id = $this->createCashOrder($customer);
        $this->assertSame([1, 1, 0], [$this->offers($winner), $this->offers($loser), $this->offers($car)]);

        Event::fake([DriverOrderOfferClosed::class]);
        Queue::fake();
        Sanctum::actingAs($winner);
        $this->postJson("/api/v1/driver/orders/{$id}/accept")->assertOk();

        $this->assertSame([1, 0], [$this->offers($winner), $this->offers($loser)]);
        Event::assertDispatched(DriverOrderOfferClosed::class, fn ($e) => $e->orderId === $id && $e->driverPublicIds === [$loser->public_id]);
        Queue::assertPushed(DismissOfferPushJob::class, fn ($job) => $job->driverIds === [$loser->id]);

        Sanctum::actingAs($loser);
        $this->getJson('/api/v1/driver/orders/available')->assertOk()->assertJsonCount(0, 'orders');
        $this->getJson("/api/v1/driver/orders/{$id}")->assertNotFound();
        $this->postJson("/api/v1/driver/orders/{$id}/accept")->assertStatus(409)->assertJsonPath('code', 'order_unavailable');

        $note = AppNotification::query()->where('user_id', $customer->id)->where('data->type', 'driver_assigned')->firstOrFail();
        $this->assertStringContainsString('Captain', $note->body_ar);
        $tracking = $this->tracking($customer, $id);
        $this->assertSame('Captain', $tracking['driver']['name']);
        $this->assertEqualsWithDelta(25.105, (float) $tracking['driver_location']['latitude'], 0.00001);
    }

    public function test_cancelled_order_disappears_from_drivers(): void
    {
        $driver = $this->completeApprovedOnlineDriver();
        $customer = $this->customer();
        $id = $this->createCashOrder($customer);

        $this->postJson("/api/v1/orders/{$id}/cancel", ['cancellation_reason' => 'Changed my mind'])->assertOk();

        $this->assertSame(0, $this->offers($driver));
    }

    public function test_declined_driver_is_not_offered_the_order_again(): void
    {
        $driver = $this->completeApprovedOnlineDriver();
        $id = $this->createCashOrder($this->customer());
        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$id}/reject")->assertOk();

        $this->assertSame(0, app(NotificationService::class)->notifyApprovedDriversNewOrder(Order::query()->findOrFail($id)));
    }

    public function test_expired_order_tells_the_customer_and_clears_offers(): void
    {
        $driver = $this->completeApprovedOnlineDriver();
        $customer = $this->customer();
        $id = $this->createCashOrder($customer);
        Order::query()->whereKey($id)->update(['offer_expires_at' => now('UTC')->subMinute()]);

        $this->artisan('rush:process-awaiting-driver-offers')->assertSuccessful();

        $this->assertSame(OrderStatus::CANCELLED, (int) Order::query()->findOrFail($id)->status_id);
        $this->assertSame(0, $this->offers($driver));
        $this->assertTrue(AppNotification::query()->where('user_id', $customer->id)->where('title_en', 'No driver available')->exists());
    }

    public function test_store_order_with_two_dropoffs_is_tracked_stop_by_stop(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888001', 'car');
        $customer = $this->customer();
        $receiver = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'phone' => '971502222222']);
        $second = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'phone' => '971503333333']);
        // Same pickup for both legs, different receivers.
        $id = $this->createCashOrder($customer, 'car', null, [[
            'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2, 'store_name' => 'Store A',
            'receiver_name' => 'C', 'receiver_phone' => '0503333333',
        ]]);

        $this->assertNull($this->tracking($customer, $id)['next_stop']);
        $actAsDriver = fn () => Sanctum::actingAs($driver);
        $actAsDriver();
        $this->postJson("/api/v1/driver/orders/{$id}/accept")->assertOk();
        $at = fn (): array => array_intersect_key($this->tracking($customer, $id)['next_stop'], array_flip(['type', 'index', 'total', 'name']));
        $this->assertSame(['type' => 'pickup', 'index' => 1, 'total' => 1, 'name' => 'Store A'], $at());

        $stops = $this->tracking($customer, $id)['stops'];
        $this->assertSame(['pickup', 'dropoff', 'dropoff'], array_column($stops, 'type'));
        [$pickup, $first, $last] = array_map(fn ($s) => $s['detail_ids'][0], $stops);

        $actAsDriver();
        $this->arriveAtStop($id, 'pickup', $pickup);
        $this->postJson("/api/v1/driver/orders/{$id}/picked-up", ['detail_id' => $pickup])->assertOk()->assertJsonPath('order.status', 'picked_up');
        $this->assertSame(['type' => 'dropoff', 'index' => 1, 'total' => 2, 'name' => 'B'], $at());

        $actAsDriver();
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $last])->assertStatus(409)->assertJsonPath('code', 'invalid_stop');
        $this->arriveAtStop($id, 'dropoff', $first, 25.3001, 55.4001);
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $first])->assertOk()->assertJsonPath('order.status', 'picked_up');
        // A retry after a lost reply changes nothing and repeats no message.
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $first])->assertOk();
        $this->assertSame(['type' => 'dropoff', 'index' => 2, 'total' => 2, 'name' => 'C'], $at());
        $this->assertSame(1, AppNotification::query()->where('user_id', $customer->id)->where('data->type', 'order_stop_delivered')->count());
        $this->assertSame(1, AppNotification::query()->where('user_id', $receiver->id)->count());
        $this->assertSame(0, AppNotification::query()->where('user_id', $second->id)->count());

        $actAsDriver();
        $this->arriveAtStop($id, 'dropoff', $last, 25.3101, 55.4101);
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $last])->assertOk()->assertJsonPath('order.status', 'delivered');
        $this->assertSame(1, AppNotification::query()->where('user_id', $customer->id)->where('data->type', 'order_delivered')->count());
        $this->assertSame(1, AppNotification::query()->where('user_id', $second->id)->count());

        $done = $this->tracking($customer, $id);
        $this->assertNull($done['next_stop']);
        $this->assertNull($done['driver_location'], 'The driver is private once the order ends.');
        $this->getJson("/api/v1/orders/{$id}")->assertOk()->assertJsonPath('order.stops.2.done', true);
    }

    public function test_order_with_two_pickups_stays_assigned_until_both_are_collected(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888001', 'car');
        $customer = $this->customer();
        // Different pickups, one shared drop-off and receiver.
        $id = $this->createCashOrder($customer, 'car', null, [[
            'dropoff_latitude' => 25.3, 'dropoff_longitude' => 55.4,
            'receiver_name' => 'B', 'receiver_phone' => '971502222222',
        ]]);
        Sanctum::actingAs($driver);
        $stops = $this->postJson("/api/v1/driver/orders/{$id}/accept")->assertOk()->json('order.stops');
        $this->assertSame(['pickup', 'pickup', 'dropoff'], array_column($stops, 'type'));

        $this->arriveAtStop($id, 'pickup', $stops[0]['detail_ids'][0], 25.1001, 55.2001);
        $this->postJson("/api/v1/driver/orders/{$id}/picked-up", ['detail_id' => $stops[0]['detail_ids'][0]])
            ->assertOk()->assertJsonPath('order.status', 'driver_assigned')->assertJsonPath('order.next_stop.name', 'Store B');
        $this->arriveAtStop($id, 'pickup', $stops[1]['detail_ids'][0], 25.1021, 55.2031);
        $this->postJson("/api/v1/driver/orders/{$id}/picked-up", ['detail_id' => $stops[1]['detail_ids'][0]])
            ->assertOk()->assertJsonPath('order.status', 'picked_up')->assertJsonPath('order.next_stop.type', 'dropoff');
        $this->arriveAtStop($id, 'dropoff', $stops[2]['detail_ids'][0]);
        $this->postJson("/api/v1/driver/orders/{$id}/delivered", ['detail_id' => $stops[2]['detail_ids'][0]])
            ->assertOk()->assertJsonPath('order.status', 'delivered');
    }
}
