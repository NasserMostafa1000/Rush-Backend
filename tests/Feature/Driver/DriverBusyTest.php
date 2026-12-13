<?php

namespace Tests\Feature\Driver;

use App\Business\Services\NotificationService;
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

/** A driver carrying an order is offline for new orders until it ends. */
class DriverBusyTest extends TestCase
{
    use CreatesDriverOrders, RefreshDatabase;

    private User $driver;

    private string $first;

    private string $second;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.fcm.fake' => true]);
        $this->driver = $this->completeApprovedOnlineDriver();
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $this->first = $this->createCashOrder($customer);
        $this->second = $this->createCashOrder($customer);
        Sanctum::actingAs($this->driver);
    }

    private function offerCount(): int
    {
        return app(NotificationService::class)->notifyApprovedDriversNewOrder(Order::query()->findOrFail($this->second));
    }

    public function test_busy_driver_is_offline_and_gets_no_other_orders(): void
    {
        $this->assertSame(1, $this->offerCount());
        $this->postJson("/api/v1/driver/orders/{$this->first}/accept")->assertOk();

        $this->getJson('/api/v1/driver/profile')->assertOk()
            ->assertJsonPath('driver.is_online', false)
            ->assertJsonPath('driver.has_active_order', true);
        $this->assertSame(0, $this->offerCount());
        $this->getJson('/api/v1/driver/orders/available')->assertOk()->assertJsonCount(0, 'orders');
        $this->postJson("/api/v1/driver/orders/{$this->second}/accept")->assertStatus(409)->assertJsonPath('code', 'driver_busy');
        $this->patchJson('/api/v1/driver/online', ['is_online' => true])->assertStatus(409)->assertJsonPath('code', 'driver_busy');

        // Still busy after pickup, and location keeps updating for the customer.
        $this->arriveAtStop($this->first, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$this->first}/picked-up")->assertOk();
        $this->assertSame(0, $this->offerCount());
        $this->patchJson('/api/v1/auth/location', ['latitude' => 25.11, 'longitude' => 55.21])->assertOk();
    }

    public function test_driver_returns_online_after_delivery(): void
    {
        $this->postJson("/api/v1/driver/orders/{$this->first}/accept")->assertOk();
        $this->arriveAtStop($this->first, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$this->first}/picked-up")->assertOk();
        $this->arriveAtStop($this->first, 'dropoff');
        $this->postJson("/api/v1/driver/orders/{$this->first}/delivered")->assertOk();

        $this->getJson('/api/v1/driver/profile')->assertJsonPath('driver.is_online', true)->assertJsonPath('driver.has_active_order', false);
        $this->assertSame(1, $this->offerCount());
        $this->postJson("/api/v1/driver/orders/{$this->second}/accept")->assertOk();
    }

    public function test_driver_is_released_when_admin_cancels_the_order(): void
    {
        $this->postJson("/api/v1/driver/orders/{$this->first}/accept")->assertOk();
        Order::query()->findOrFail($this->first)->update(['status_id' => OrderStatus::CANCELLED]);

        $this->assertSame(1, $this->offerCount());
    }

    public function test_dashboard_lists_busy_driver_as_offline(): void
    {
        $this->postJson("/api/v1/driver/orders/{$this->first}/accept")->assertOk();

        $this->actingAs(User::factory()->create(['user_role_id' => UserRole::ADMIN]));
        Livewire::test(ListDrivers::class)
            ->assertTableColumnStateSet('driverProfile.is_online', false, $this->driver)
            ->filterTable('is_online', true)
            ->assertCanNotSeeTableRecords([$this->driver])
            ->filterTable('is_online', false)
            ->assertCanSeeTableRecords([$this->driver]);
    }
}
