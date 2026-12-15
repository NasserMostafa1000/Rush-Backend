<?php

namespace Tests\Feature\Order;

use App\Business\Services\SavedAddressService;
use App\Data\Models\SavedAddress;
use App\Data\Models\Service;
use App\Data\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RememberPickupAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_order_saves_pickup_once(): void
    {
        $user = User::factory()->create();
        $row = [
            'pickup_latitude' => 25.08, 'pickup_longitude' => 55.14,
            'pickup_address' => 'Dubai Marina', 'pickup_building_name' => 'Tower A',
            'pickup_apartment_number' => '1203', 'pickup_place_type' => 'work',
            'dropoff_latitude' => 25.2, 'dropoff_longitude' => 55.3, 'dropoff_address' => 'Other',
        ];
        $svc = app(SavedAddressService::class);
        $svc->rememberFromOrder($user, Service::SEND_A_PACKAGE, [$row]);
        $svc->rememberFromOrder($user, Service::SEND_A_PACKAGE, [$row]);

        $saved = SavedAddress::query()->where('user_id', $user->id)->get();
        $this->assertCount(1, $saved);
        $this->assertSame('work', $saved[0]->label);
        $this->assertSame('1203', $saved[0]->apartment_number);
        $this->assertSame('Tower A', $saved[0]->building_name);
    }

    public function test_receive_order_saves_dropoff(): void
    {
        $user = User::factory()->create();
        app(SavedAddressService::class)->rememberFromOrder($user, Service::RECEIVE_A_PACKAGE, [[
            'pickup_latitude' => 25.08, 'pickup_longitude' => 55.14, 'pickup_address' => 'Sender',
            'dropoff_latitude' => 25.2, 'dropoff_longitude' => 55.3, 'dropoff_address' => 'My home',
        ]]);

        $this->assertSame('My home', SavedAddress::query()->where('user_id', $user->id)->value('address'));
    }
}
