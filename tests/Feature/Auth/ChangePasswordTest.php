<?php

namespace Tests\Feature\Auth;

use App\Data\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChangePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_without_password_can_set_password(): void
    {
        $user = User::factory()->create(['password' => null]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('user.has_password', true);

        $this->assertTrue(Hash::check('secret123', (string) $user->fresh()->password));
    }

    public function test_user_with_password_must_send_current_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('old-pass-1'),
        ]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'password' => 'new-pass-1',
            'password_confirmation' => 'new-pass-1',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'current_password_required');

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-pass',
            'password' => 'new-pass-1',
            'password_confirmation' => 'new-pass-1',
        ])->assertStatus(401)
            ->assertJsonPath('code', 'current_password_invalid');

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'old-pass-1',
            'password' => 'new-pass-1',
            'password_confirmation' => 'new-pass-1',
        ])->assertOk()
            ->assertJsonPath('user.has_password', true);

        $this->assertTrue(Hash::check('new-pass-1', (string) $user->fresh()->password));
    }

    public function test_password_confirmation_must_match(): void
    {
        $user = User::factory()->create(['password' => null]);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/auth/password', [
            'password' => 'secret123',
            'password_confirmation' => 'secret999',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'password_mismatch');
    }

    public function test_me_includes_has_password_flag(): void
    {
        $user = User::factory()->create(['password' => null]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.has_password', false);
    }
}
