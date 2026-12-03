<?php

namespace Tests\Feature\Auth;

use App\Data\Models\MediaFile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\StoreResource\Pages\EditStore;
use App\Filament\Resources\StoreResource\Pages\ListStores;
use App\Filament\Resources\StoreResource\Pages\ViewStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class StoreLicenseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['services.media.fake' => false, 'services.media.disk' => 'public']);
    }

    private function registerStore()
    {
        return $this->post('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => '+971501112222',
            'user_type' => 'store',
            'name' => 'Flower Shop',
            'license_number' => 'DED-778899',
            'license_image' => UploadedFile::fake()->create('licence.jpg', 150, 'image/jpeg'),
        ], ['Accept' => 'application/json']);
    }

    public function test_licence_photo_and_number_are_saved_and_shown_in_dashboard(): void
    {
        $this->registerStore()->assertCreated()->assertJsonPath('user.license_number', 'DED-778899');

        $store = User::query()->where('phone', '971501112222')->firstOrFail();
        Storage::disk('public')->assertExists($store->license_image_path);
        $this->assertSame($store->id, MediaFile::query()->where('path', $store->license_image_path)->value('uploaded_by'));

        $this->actingAs(User::factory()->create(['user_role_id' => UserRole::ADMIN]));
        $file = basename($store->license_image_path);
        Livewire::test(ListStores::class)->assertCanSeeTableRecords([$store])->assertSee($file);
        Livewire::test(ViewStore::class, ['record' => $store->public_id])
            ->assertFormSet(['license_number' => 'DED-778899'])
            ->assertSeeHtml($file.'"');
        Livewire::test(EditStore::class, ['record' => $store->public_id])
            ->fillForm(['license_number' => 'DED-1'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('DED-1', $store->fresh()->license_number);
        $this->assertNotNull($store->fresh()->license_image_path);
    }

    public function test_file_is_not_stored_when_phone_verification_fails(): void
    {
        config(['rush.auth.phone_otp_required' => true, 'rush.auth.phone_otp_demo' => null]);

        $this->registerStore()->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, MediaFile::query()->count());
    }
}
