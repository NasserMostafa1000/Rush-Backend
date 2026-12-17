<?php

namespace Tests\Feature\Order;

use App\Business\Services\NotificationService;
use App\Business\Support\DriverRatingPriority;
use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

class LowRatingPriorityTest extends TestCase
{
    use CreatesDriverOrders, RefreshDatabase;

    public function test_low_rated_driver_gets_new_orders_only_after_the_delay(): void
    {
        AppSetting::setValue(DriverRatingPriority::THRESHOLD_KEY, '2');
        AppSetting::setValue(DriverRatingPriority::DELAY_KEY, '2');

        $good = $this->completeApprovedOnlineDriver('971508877001');
        $bad = $this->completeApprovedOnlineDriver('971508877002');
        foreach ([$good, $bad] as $d) {
            Sanctum::actingAs($d);
            $this->patchJson('/api/v1/auth/location', ['latitude' => 25.1 + 1 / 111.32, 'longitude' => 55.2])->assertOk();
        }

        // One past order rated 1 star for the bad driver, 5 stars for the good one.
        $customer = User::factory()->create();
        foreach ([[$bad, 1], [$good, 5]] as [$driver, $stars]) {
            $past = Order::query()->findOrFail($this->createCashOrder($customer));
            $past->forceFill(['driver_id' => $driver->id, 'rating' => $stars, 'status_id' => \App\Data\Models\OrderStatus::DELIVERED])->save();
        }
        Cache::flush();
        $this->assertSame([(int) $bad->id], DriverRatingPriority::lowRatedIds());

        $order = Order::query()->findOrFail($this->createCashOrder($customer));
        $notify = app(NotificationService::class);

        // Fresh order: only the well-rated driver hears about it or sees it.
        $this->assertSame(1, $notify->notifyApprovedDriversNewOrder($order));
        Sanctum::actingAs($bad);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(0, 'orders');
        Sanctum::actingAs($good);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(1, 'orders');
        $this->assertFalse(DriverRatingPriority::releaseDue($order));

        // After the delay the low-rated driver is told once and can see it.
        $this->travel(3)->minutes();
        $this->assertTrue(DriverRatingPriority::releaseDue($order));
        $this->assertFalse(DriverRatingPriority::releaseDue($order));
        $this->assertSame(1, $notify->notifyApprovedDriversNewOrder($order, null, onlyLowRated: true));
        Sanctum::actingAs($bad);
        $this->getJson('/api/v1/driver/orders/available')->assertJsonCount(1, 'orders');
    }
}
