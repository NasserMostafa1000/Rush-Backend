<?php

namespace Tests\Feature\Admin;

use App\Business\Exceptions\ApiException;
use App\Business\Services\OrderAssignmentService;
use App\Data\Models\AppNotification;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\OrderStatusEvent;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Pages\OrderAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

/** Dashboard page: give an order to a driver, or move it to another one. */
class OrderAssignmentTest extends TestCase
{
    use CreatesDriverOrders;
    use RefreshDatabase;

    private function offline(User $driver): User
    {
        DriverProfile::query()->where('user_id', $driver->id)->update(['is_online' => false]);

        return $driver->fresh(['driverProfile']);
    }

    private function lastNotificationType(User $user): ?string
    {
        return AppNotification::query()->where('user_id', $user->id)->latest('id')->first()?->data['type'] ?? null;
    }

    private function service(): OrderAssignmentService
    {
        return app(OrderAssignmentService::class);
    }

    public function test_admin_assigns_waiting_order_to_an_offline_driver_and_he_is_notified(): void
    {
        $driver = $this->offline($this->completeApprovedOnlineDriver('971508889001'));
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        $order = $this->service()->assign($orderId, $driver);

        $this->assertSame((int) $driver->id, (int) $order->driver_id);
        $this->assertSame(OrderStatus::DRIVER_ASSIGNED, (int) $order->status_id);
        $this->assertSame('order_assigned_by_admin', $this->lastNotificationType($driver));

        // Offline, he still finds the order in his list.
        Sanctum::actingAs($driver);
        $this->getJson('/api/v1/driver/orders')
            ->assertOk()
            ->assertJsonFragment(['id' => $orderId]);
    }

    public function test_admin_moves_order_to_another_driver(): void
    {
        $first = $this->completeApprovedOnlineDriver('971508889002');
        $second = $this->offline($this->completeApprovedOnlineDriver('971508889003'));
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($first);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->arriveAtStop($orderId, 'pickup');

        $order = $this->service()->assign($orderId, $second);

        $this->assertSame((int) $second->id, (int) $order->driver_id);
        $this->assertSame(OrderStatus::DRIVER_ASSIGNED, (int) $order->status_id);
        $this->assertNull($order->details->first()->pickup_arrived_at, 'New driver starts the trip from scratch.');
        $this->assertSame('order_assigned_by_admin', $this->lastNotificationType($second));
        $this->assertSame('order_unassigned', $this->lastNotificationType($first));
        $this->assertTrue(OrderStatusEvent::query()
            ->where('order_id', $orderId)
            ->where('note', 'like', 'Reassigned by admin%')
            ->exists());
    }

    public function test_picked_up_order_cannot_change_driver(): void
    {
        $first = $this->completeApprovedOnlineDriver('971508889004');
        $second = $this->completeApprovedOnlineDriver('971508889005');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($first);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->arriveAtStop($orderId, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();

        $this->expectException(ApiException::class);
        $this->service()->assign($orderId, $second);
    }

    public function test_driver_with_wrong_vehicle_is_refused_and_not_listed(): void
    {
        $car = $this->completeApprovedOnlineDriver('971508889006', 'car');
        $bike = $this->completeApprovedOnlineDriver('971508889007');
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer, 'motorcycle');
        $order = Order::query()->findOrFail($orderId);

        $ids = $this->service()->eligibleDrivers($order)->pluck('id')->all();
        $this->assertContains($bike->id, $ids);
        $this->assertNotContains($car->id, $ids);

        try {
            $this->service()->assign($orderId, $car);
            $this->fail('Car driver must be refused.');
        } catch (ApiException $e) {
            $this->assertSame('transportation_mismatch', $e->errorCode);
        }
        $this->assertNull(Order::query()->findOrFail($orderId)->driver_id);
    }

    public function test_search_finds_drivers_by_name_and_phone_and_skips_unapproved(): void
    {
        $ali = $this->completeApprovedOnlineDriver('971508889008');
        $ali->forceFill(['name' => 'Ali Hassan'])->save();
        $omar = $this->completeApprovedOnlineDriver('971508889009');
        $omar->forceFill(['name' => 'Omar Saeed'])->save();
        DriverProfile::query()->where('user_id', $omar->id)->update(['verification_status' => 'rejected']);
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $order = Order::query()->findOrFail($this->createCashOrder($customer));

        $byName = $this->service()->eligibleDrivers($order, 'ali')->pluck('id')->all();
        $this->assertSame([$ali->id], $byName);
        $byPhone = $this->service()->eligibleDrivers($order, '9008')->pluck('id')->all();
        $this->assertSame([$ali->id], $byPhone);
        $this->assertSame([], $this->service()->eligibleDrivers($order, 'omar')->pluck('id')->all());
    }

    public function test_dashboard_page_lists_orders_and_assigns_from_the_action(): void
    {
        $driver = $this->offline($this->completeApprovedOnlineDriver('971508889010'));
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web');

        Livewire::test(OrderAssignment::class)
            ->assertOk()
            ->assertCanSeeTableRecords([Order::query()->findOrFail($orderId)])
            ->callTableAction('assign', $orderId, data: ['driver_id' => $driver->id])
            ->assertHasNoTableActionErrors();

        $this->assertSame((int) $driver->id, (int) Order::query()->findOrFail($orderId)->driver_id);
        $this->assertSame('order_assigned_by_admin', $this->lastNotificationType($driver));

        $this->withSession(['admin_locale' => 'ar'])
            ->get('/admin/order-assignment')
            ->assertOk()
            ->assertSee('إسناد الطلب تلقائياً');
    }
}
