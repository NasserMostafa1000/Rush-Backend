<?php

namespace Tests\Feature\App;

use App\Business\Support\AppVersionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_saved_rules_per_app(): void
    {
        AppVersionSettings::save('driver', [
            'latest_version' => '2.5.0',
            'min_version' => '2.4.0',
            'android_url' => 'https://play.google.com/store/apps/details?id=ae.rush.rush_driver',
            'ios_url' => '',
        ]);

        $this->getJson('/api/v1/app-version/driver')
            ->assertOk()
            ->assertJsonPath('app_version.latest_version', '2.5.0')
            ->assertJsonPath('app_version.min_version', '2.4.0')
            ->assertJsonPath('app_version.ios_url', null);

        $this->getJson('/api/v1/app-version/customer')
            ->assertOk()
            ->assertJsonPath('app_version.min_version', null);
    }

    public function test_unknown_app_is_404(): void
    {
        $this->getJson('/api/v1/app-version/admin')->assertNotFound();
    }
}
