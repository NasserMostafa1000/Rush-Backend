<?php

namespace Tests\Feature\Catalog;

use App\Business\Support\TripRules;
use App\Data\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleKmPriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_car_and_motorcycle_have_their_own_km_price(): void
    {
        $s = Service::query()->find(Service::SEND_A_PACKAGE);
        $s->forceFill(['standard_price' => 4, 'car_price_per_km' => 7])->save();

        $this->assertSame(4.0, TripRules::kmRate($s->fresh(), 'motorcycle'));
        $this->assertSame(7.0, TripRules::kmRate($s->fresh(), 'car'));

        $row = app(\App\Business\Services\CatalogService::class)->presentService($s->fresh());
        $this->assertSame('7.00', $row['car_price_per_km']);
    }
}
