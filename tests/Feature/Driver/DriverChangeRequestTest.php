<?php

namespace Tests\Feature\Driver;

use App\Business\Services\DriverService;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Approved drivers' edits wait for the admin; admins can ask for fixes. */
class DriverChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private function approvedDriver(): User
    {
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER, 'name' => 'Old Name']);
        DriverProfile::query()->create([
            'user_id' => $driver->id,
            'verification_status' => DriverProfile::STATUS_APPROVED,
            'bank_name' => 'Old Bank',
        ]);

        return $driver;
    }

    public function test_approved_driver_edit_waits_for_admin_and_stays_online(): void
    {
        $driver = $this->approvedDriver();
        Sanctum::actingAs($driver);

        $this->patchJson('/api/v1/driver/profile', ['name' => 'New Name', 'bank_name' => 'New Bank'])
            ->assertOk()
            ->assertJsonPath('driver.verification_status', 'approved')
            ->assertJsonPath('driver.has_pending_changes', true)
            ->assertJsonPath('driver.bank_name', 'Old Bank');
        $this->assertSame('Old Name', $driver->fresh()->name);

        app(DriverService::class)->approvePendingChanges($driver->fresh());
        $this->assertSame('New Name', $driver->fresh()->name);
        $this->assertSame('New Bank', $driver->fresh()->driverProfile->bank_name);
        $this->assertNull($driver->fresh()->driverProfile->pending_changes);
    }

    public function test_rejected_changes_keep_old_data(): void
    {
        $driver = $this->approvedDriver();
        Sanctum::actingAs($driver);
        $this->patchJson('/api/v1/driver/profile', ['bank_name' => 'New Bank'])->assertOk();

        app(DriverService::class)->rejectPendingChanges($driver->fresh(), 'Wrong bank');
        $this->assertSame('Old Bank', $driver->fresh()->driverProfile->bank_name);
        $this->assertNull($driver->fresh()->driverProfile->pending_changes);
    }

    public function test_admin_can_request_specific_fixes_then_driver_resubmits(): void
    {
        $driver = $this->approvedDriver();
        app(DriverService::class)->requestChanges($driver, ['national_id_front', 'bogus'], 'ID photo is blurry');

        Sanctum::actingAs($driver);
        $this->getJson('/api/v1/driver/profile')
            ->assertOk()
            ->assertJsonPath('driver.verification_status', 'changes_requested')
            ->assertJsonPath('driver.can_go_online', false)
            ->assertJsonPath('driver.requested_fields', ['national_id_front'])
            ->assertJsonPath('driver.verification_note', 'ID photo is blurry');
    }

    public function test_admin_view_page_shows_pending_changes(): void
    {
        $driver = $this->approvedDriver();
        Sanctum::actingAs($driver);
        $this->patchJson('/api/v1/driver/profile', ['bank_name' => 'New Bank'])->assertOk();

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web')->withSession(['admin_locale' => 'ar'])
            ->get('/admin/drivers/'.$driver->getRouteKey())
            ->assertOk()
            ->assertSee('تعديلات بانتظار الموافقة')
            ->assertSee('New Bank');
    }
}
