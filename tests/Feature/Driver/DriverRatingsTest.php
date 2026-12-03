<?php

namespace Tests\Feature\Driver;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverRatingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_rating_appears_on_driver_ratings_and_profile(): void
    {
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'name' => 'Mariam Hassan']);
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER, 'name' => 'Captain']);
        \App\Data\Models\DriverProfile::query()->create([
            'user_id' => $driver->id,
            'verification_status' => 'approved',
        ]);

        $order = Order::query()->create([
            'id' => 'RSH-RATE01',
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'service_id' => 1,
            'status_id' => OrderStatus::DELIVERED,
            'payer' => 'sender',
            'pickup_timing' => 'asap',
            'subtotal' => 50,
            'total' => 50,
            'currency' => 'AED',
            'ordered_at' => now('UTC'),
            'delivered_at' => now('UTC'),
        ]);

        Sanctum::actingAs($customer);
        $this->postJson('/api/v1/orders/'.$order->id.'/rate', [
            'rating' => 5,
            'comment' => 'Quick delivery and polite service, bag in perfect condition.',
        ])->assertOk()
            ->assertJsonPath('order.rating', 5);

        Sanctum::actingAs($driver);
        $this->getJson('/api/v1/driver/profile')
            ->assertOk()
            ->assertJsonPath('driver.rating', 5)
            ->assertJsonPath('driver.ratings_count', 1);

        $this->getJson('/api/v1/driver/ratings')
            ->assertOk()
            ->assertJsonPath('ratings.count', 1)
            ->assertJsonPath('ratings.average', 5)
            ->assertJsonPath('ratings.recent.0.order_id', 'RSH-RATE01')
            ->assertJsonPath('ratings.recent.0.rating', 5);

        $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1);
    }
}
