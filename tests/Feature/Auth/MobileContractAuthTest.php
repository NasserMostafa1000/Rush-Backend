<?php

namespace Tests\Feature\Auth;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Auth flows matching Flutter AuthRemoteDataSource JSON bodies.
 */
class MobileContractAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_person_register_and_login_with_plus_phone(): void
    {
        $register = $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'name' => 'Flutter Person',
            'user_type' => 'personal',
            'phone' => '+971507771111',
            'preferred_language' => 'en',
        ]);

        $register->assertCreated()
            ->assertJsonPath('user.user_type', 'personal')
            ->assertJsonPath('user.phone', '971507771111')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'phone']]);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'phone',
            'phone' => '+971507771111',
        ])->assertOk()
            ->assertJsonPath('user.phone', '971507771111')
            ->assertJsonStructure(['token', 'user']);
    }

    public function test_store_register_without_license_when_not_required(): void
    {
        config(['rush.auth.store_license_required' => false]);

        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'name' => 'Flutter Store',
            'user_type' => 'store',
            'phone' => '+971508881111',
        ])->assertCreated()
            ->assertJsonPath('user.user_type', 'store');
    }

    public function test_store_register_requires_license_when_enabled(): void
    {
        config(['rush.auth.store_license_required' => true]);

        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'name' => 'Strict Store',
            'user_type' => 'store',
            'phone' => '+971509991111',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'license_required');
    }

    public function test_login_unknown_phone_returns_404(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'phone',
            'phone' => '+971500000001',
        ])->assertNotFound()
            ->assertJsonPath('code', 'account_not_found');
    }

    public function test_demo_seeded_style_store_login(): void
    {
        User::factory()->create([
            'phone' => '971509998877',
            'user_role_id' => UserRole::STORE,
            'name' => 'Demo Store',
            'phone_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'login_provider_name' => 'phone',
            'phone' => '+971509998877',
        ])->assertOk()
            ->assertJsonPath('user.user_type', 'store');
    }

    public function test_phone_check_reports_existence_and_role_filter(): void
    {
        User::factory()->create([
            'phone' => '971501112233',
            'user_role_id' => UserRole::DRIVER,
            'phone_verified_at' => now(),
        ]);

        $this->postJson('/api/v1/auth/phone/check', [
            'phone' => '+971501112233',
        ])->assertOk()
            ->assertJsonPath('exists', true)
            ->assertJsonPath('user_type', 'driver');

        $this->postJson('/api/v1/auth/phone/check', [
            'phone' => '+971501112233',
            'user_type' => 'driver',
        ])->assertOk()->assertJsonPath('exists', true);

        $this->postJson('/api/v1/auth/phone/check', [
            'phone' => '+971501112233',
            'user_type' => 'personal',
        ])->assertOk()->assertJsonPath('exists', false);

        $this->postJson('/api/v1/auth/phone/check', [
            'phone' => '+971509999999',
        ])->assertOk()->assertJsonPath('exists', false);
    }
}
