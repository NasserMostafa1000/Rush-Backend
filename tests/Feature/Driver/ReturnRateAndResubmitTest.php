<?php

namespace Tests\Feature\Driver;

use App\Business\Services\DriverService;
use App\Data\Models\AppNotification;
use App\Data\Models\AppSetting;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Support\AdminAttention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesDriverOrders;
use Tests\TestCase;

/**
 * Return price set by the admin, and a rejected driver resubmitting.
 */
class ReturnRateAndResubmitTest extends TestCase
{
    use CreatesDriverOrders;
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function cancelAfterWait(string $phone): array
    {
        AppSetting::setValue('order.dropoff_wait_minutes', '15');
        $driver = $this->completeApprovedOnlineDriver($phone);
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $orderId = $this->createCashOrder($customer);

        Sanctum::actingAs($driver);
        $this->postJson("/api/v1/driver/orders/{$orderId}/accept")->assertOk();
        $this->arriveAtStop($orderId, 'pickup');
        $this->postJson("/api/v1/driver/orders/{$orderId}/picked-up")->assertOk();
        $this->arriveAtStop($orderId, 'dropoff');
        $this->travel(16)->minutes();

        return $this->postJson("/api/v1/driver/orders/{$orderId}/cancel", [
            'latitude' => 25.3001,
            'longitude' => 55.4001,
            'reason' => 'No answer',
        ])->assertOk()->json('cancellation_fee');
    }

    public function test_return_trip_uses_the_admin_return_rate(): void
    {
        AppSetting::setValue('order.return_per_km_motorcycle', '7.5');

        $fee = $this->cancelAfterWait('971508888401');

        $this->assertSame(7.5, (float) $fee['return_per_km_rate']);
        $km = (float) max(1, (int) ceil((float) $fee['return_distance_km']));
        $this->assertEqualsWithDelta($km * 7.5, (float) $fee['return_distance_fee'], 0.01);
    }

    public function test_empty_return_rate_falls_back_to_outbound_rate(): void
    {
        AppSetting::setValue('order.return_per_km_motorcycle', '');
        AppSetting::setValue('order.return_per_km_car', '99');

        $fee = $this->cancelAfterWait('971508888402');

        $this->assertNotSame(99.0, (float) $fee['return_per_km_rate']);
        $this->assertNotSame(7.5, (float) $fee['return_per_km_rate']);
    }

    public function test_rejected_driver_can_update_and_resubmit_and_admin_is_alerted(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $driver = $this->completeApprovedOnlineDriver('971508888403');
        app(DriverService::class)->setVerificationStatus($driver->fresh(), DriverProfile::STATUS_REJECTED, 'Blurry ID');
        $before = collect(AdminAttention::items())->firstWhere('key', 'drivers')['count'];

        Sanctum::actingAs($driver->fresh());
        $this->post('/api/v1/driver/documents', [
            'national_id_front' => UploadedFile::fake()->create('new.jpg', 40, 'image/jpeg'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            // Stays rejected so the app keeps the "Send for review" button.
            ->assertJsonPath('driver.verification_status', 'rejected');

        $this->post('/api/v1/driver/vehicle', [
            'transportation' => 'car',
            'model' => 'Corolla',
            'color' => 'White',
            'plate_number' => 'D-88403',
            'vehicle_image' => UploadedFile::fake()->create('car.jpg', 40, 'image/jpeg'),
            'document' => UploadedFile::fake()->create('reg.jpg', 40, 'image/jpeg'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('driver.verification_status', 'rejected');

        $this->postJson('/api/v1/driver/submit')
            ->assertOk()
            ->assertJsonPath('driver.verification_status', 'under_review');

        $after = collect(AdminAttention::items())->firstWhere('key', 'drivers')['count'];
        $this->assertSame($before + 1, $after);

        $note = AppNotification::query()->where('user_id', $admin->id)->latest('id')->first();
        $this->assertNotNull($note);
        $this->assertSame('driver_resubmitted', $note->data['type'] ?? null);
    }

    public function test_vehicle_color_is_saved_as_free_text(): void
    {
        $driver = $this->completeApprovedOnlineDriver('971508888404');
        app(DriverService::class)->setVerificationStatus($driver->fresh(), DriverProfile::STATUS_REJECTED, 'x');
        Sanctum::actingAs($driver->fresh());

        $this->post('/api/v1/driver/vehicle', [
            'transportation' => 'motorcycle',
            'model' => 'Boxer',
            'color' => 'Dark metallic blue',
            'plate_number' => 'D-88404',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('driver.vehicle.color', 'Dark metallic blue');
    }

    public function test_admin_settings_page_saves_return_rates(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin, 'web');

        \Livewire\Livewire::test(\App\Filament\Pages\PlatformSettings::class)
            ->set('data.return_per_km_car', '4.25')
            ->set('data.return_per_km_motorcycle', '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('4.25', AppSetting::getValue('order.return_per_km_car'));
        $this->assertSame('', (string) AppSetting::getValue('order.return_per_km_motorcycle'));
    }
}
