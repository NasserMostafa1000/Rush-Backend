<?php

namespace Tests\Feature\Admin;

use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Pages\LiveTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LiveTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_map_lists_drivers_with_their_shipments(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER, 'name' => 'Sami']);
        DriverProfile::query()->create([
            'user_id' => $driver->id, 'verification_status' => 'approved', 'is_online' => true,
            'last_latitude' => 25.2, 'last_longitude' => 55.27,
        ]);
        $customer = User::factory()->create(['name' => 'Mona']);
        foreach (['RSH-LIV001' => OrderStatus::PICKED_UP, 'RSH-LIV002' => OrderStatus::DRIVER_ASSIGNED] as $id => $st) {
            Order::query()->create([
                'id' => $id, 'user_id' => $customer->id, 'service_id' => 1, 'status_id' => $st,
                'total' => 30, 'subtotal' => 30, 'payment_method' => 'cash', 'payer' => 'receiver',
                'driver_id' => $driver->id, 'queue_position' => $id === 'RSH-LIV001' ? 1 : 2,
                'ordered_at' => now('UTC'),
            ]);
            OrderDetail::query()->forceCreate([
                'id' => 'DET-'.$id, 'order_id' => $id, 'transportation_id' => 1, 'delivery_speed_id' => 1,
                'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2, 'pickup_address' => 'Marina',
                'dropoff_latitude' => 25.15, 'dropoff_longitude' => 55.25, 'dropoff_address' => 'JBR',
                'sender_name' => 'A', 'sender_phone' => '9715', 'receiver_name' => 'B', 'receiver_phone' => '9716',
                'inside_the_package' => 'Docs', 'position' => 1, 'collect_amount' => 100,
            ]);
        }

        $this->actingAs($admin, 'web')->withSession(['admin_locale' => 'ar'])->get('/admin/live-tracking')
            ->assertOk()->assertSee('التتبع المباشر');

        $data = Livewire::actingAs($admin)->test(LiveTracking::class)->instance()->snapshot();
        $this->assertCount(1, $data['drivers']);
        $d = $data['drivers'][0];
        $this->assertSame('Sami', $d['name']);
        $this->assertCount(2, $d['orders']);
        $this->assertTrue($d['orders'][0]['current']);
        $this->assertSame('RSH-LIV001', $d['orders'][0]['id']);
        $this->assertSame('100.00 AED', $d['orders'][0]['goods']);
        $this->assertStringContainsString('Mona', $d['orders'][1]['customer']);
        $this->assertNotNull($d['route']);
    }
}
