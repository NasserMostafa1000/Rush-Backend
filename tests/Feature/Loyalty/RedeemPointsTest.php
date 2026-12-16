<?php

namespace Tests\Feature\Loyalty;

use App\Data\Models\AppSetting;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RedeemPointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_points_turn_into_balance_at_the_admin_rate(): void
    {
        AppSetting::setValue('loyalty.aed_per_point', '0.5');
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'loyalty_points' => 100]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/loyalty/redeem', ['points' => 40])->assertOk()
            ->assertJsonPath('points', 40)->assertJsonPath('balance', 60)
            ->assertJsonPath('wallet.balance', '20.00');

        $this->postJson('/api/v1/loyalty/redeem')->assertOk()
            ->assertJsonPath('points', 60)->assertJsonPath('wallet.balance', '50.00');
        $this->assertSame(0, (int) $user->fresh()->loyalty_points);

        $this->postJson('/api/v1/loyalty/redeem')->assertStatus(422);
    }
}
