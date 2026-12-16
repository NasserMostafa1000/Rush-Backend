<?php

namespace Tests\Feature\Driver;

use App\Business\Services\LocationService;
use App\Business\Support\TripRules;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_driver_pings_are_saved_only_after_time_or_movement(): void
    {
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER]);
        $svc = app(LocationService::class);

        $svc->update($driver, 25.2000, 55.2700);
        $first = $driver->fresh()->location_updated_at;

        // 5 m later, 1 s later: not written.
        $this->travel(1)->seconds();
        $svc->update($driver->fresh(), 25.20004, 55.2700);
        $this->assertEquals($first, $driver->fresh()->location_updated_at);

        // ~110 m away: written.
        $svc->update($driver->fresh(), 25.2010, 55.2700);
        $this->assertEqualsWithDelta(25.2010, (float) $driver->fresh()->latitude, 0.00001);
    }

    public function test_offer_radius_has_a_cap(): void
    {
        $this->assertSame(20000, TripRules::maxOfferRadiusMeters());
    }
}
