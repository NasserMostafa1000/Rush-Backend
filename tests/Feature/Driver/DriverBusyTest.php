<?php

namespace Tests\Feature\Driver;

use App\Business\Services\NotificationService;
use App\Business\Support\DriverQueue;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\DriverResource\Pages\ListDrivers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

/**
 * Rush needs a free driver and blocks other offers; Standard orders queue
 * up to DriverQueue::max() and are worked one by one in accept order.
 */
class DriverBusyTest extends TestCase
{
    use CreatesDriverOrders, RefreshDatabase;

    private User $driver;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.fcm.fake' => true]);
        $this->driver = $this->completeApprovedOnlineDriver();
        $this->customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
    }

    private function order(string $speed = 'standard'): string
    {
        $id = $this->createCashOrder($this->customer, speed: $speed);
        Sanctum::actingAs($this->driver);

        return $id;
    }

    private function offerCount(string $orderId): int
    {
        return app(NotificationService::class)->notifyApprovedDriversNewOrder(Order::query()->findOrFail($orderId));
    }

    private function accept(string $id): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/driver/orders/{$id}/accept");
    }

    public function test_rush_order_blocks_every_other_offer(): void
    {
        $rush = $this->order('rush');
        $standard = $this->order();
        $this->accept($rush)->assertOk();

        $this->getJson('/api/v1/driver/profile')->assertOk()
            ->assertJsonPath('driver.is_online', false)
            ->assertJsonPath('driver.has_active_order', true);
        $this->assertSame(0, $this->offerCount($standard));
        $this->getJson('/api/v1/driver/orders/available')->assertOk()->assertJsonCount(0, 'orders');
        $this->accept($standard)->assertStatus(409)->assertJsonPath('code', 'driver_busy');
        $this->patchJson('/api/v1/driver/online', ['is_online' => true])->assertStatus(409)->assertJsonPath('code', 'driver_busy');
    }

    public function test_driver_with_standard_order_gets_standard_but_not_rush(): void
    {
        $first = $this->order();
        $standard = $this->order();
        $rush = $this->order('rush');
        $this->accept($first)->assertOk();

        $this->getJson('/api/v1/driver/profile')->assertJsonPath('driver.is_online', true);
        $this->assertSame(1, $this->offerCount($standard));
        $this->assertSame(0, $this->offerCount($rush));
        $ids = collect($this->getJson('/api/v1/driver/orders/available')->json('orders'))->pluck('id');
        $this->assertTrue($ids->contains($standard));
        $this->assertFalse($ids->contains($rush));
        $this->accept($rush)->assertStatus(409);
        $this->accept($standard)->assertOk();
    }

    public function test_queue_is_capped_and_worked_in_order(): void
    {
        $ids = [];
        for ($i = 0; $i < DriverQueue::max() + 1; $i++) {
            $ids[] = $this->order();
        }
        foreach (array_slice($ids, 0, DriverQueue::max()) as $id) {
            $this->accept($id)->assertOk();
        }
        $this->accept($ids[DriverQueue::max()])->assertStatus(409)->assertJsonPath('code', 'driver_busy');
        $this->getJson('/api/v1/driver/profile')->assertJsonPath('driver.is_online', false);

        // Active list comes current first.
        $active = collect($this->getJson('/api/v1/driver/orders?scope=active')->json('orders'))->pluck('id')->all();
        $this->assertSame(array_slice($ids, 0, DriverQueue::max()), $active);

        // A queued order cannot be started before the current one.
        $this->postJson("/api/v1/driver/orders/{$ids[1]}/arrive", [
            'stop_type' => 'pickup', 'latitude' => 25.1001, 'longitude' => 55.2001,
        ])->assertStatus(409)->assertJsonPath('code', 'order_queued');

        // The customer of the third order sees its queue place, no live location.
        Sanctum::actingAs($this->customer);
        $this->getJson("/api/v1/orders/{$ids[2]}")->assertOk()
            ->assertJsonPath('order.queue.position', 3)
            ->assertJsonPath('order.queue.ahead', 2);
        $this->getJson("/api/v1/orders/{$ids[2]}/tracking")->assertOk()
            ->assertJsonPath('tracking.driver_location', null)
            ->assertJsonPath('tracking.queue.position', 3);
        $this->getJson("/api/v1/orders/{$ids[0]}")->assertJsonPath('order.queue', null);

        // Finishing the first moves everyone up.
        Sanctum::actingAs($this->driver);
        $this->arriveAtStop($ids[0], 'pickup');
        $this->postJson("/api/v1/driver/orders/{$ids[0]}/picked-up")->assertOk();
        $this->arriveAtStop($ids[0], 'dropoff');
        $this->postJson("/api/v1/driver/orders/{$ids[0]}/delivered")->assertOk();

        $this->getJson('/api/v1/driver/profile')->assertJsonPath('driver.is_online', true);
        Sanctum::actingAs($this->customer);
        $this->getJson("/api/v1/orders/{$ids[1]}")->assertJsonPath('order.queue', null);
        $this->getJson("/api/v1/orders/{$ids[2]}")->assertJsonPath('order.queue.position', 2);
    }

    public function test_driver_is_released_when_admin_cancels_the_order(): void
    {
        $rush = $this->order('rush');
        $other = $this->order('rush');
        $this->accept($rush)->assertOk();
        Order::query()->findOrFail($rush)->update(['status_id' => OrderStatus::CANCELLED]);

        $this->assertSame(1, $this->offerCount($other));
    }

    public function test_dashboard_lists_rush_busy_driver_as_offline(): void
    {
        $this->accept($this->order('rush'))->assertOk();

        $this->actingAs(User::factory()->create(['user_role_id' => UserRole::ADMIN]));
        Livewire::test(ListDrivers::class)
            ->assertTableColumnStateSet('driverProfile.is_online', false, $this->driver)
            ->filterTable('is_online', true)
            ->assertCanNotSeeTableRecords([$this->driver])
            ->filterTable('is_online', false)
            ->assertCanSeeTableRecords([$this->driver]);
    }
}
