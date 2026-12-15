<?php

namespace Tests\Feature\Dindex;

use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_agent_page_and_driver_page_render_for_an_admin(): void
    {
        config(['dindex.api_key' => 'key', 'rush.admin_ai_enabled' => true]);
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER]);
        DriverProfile::query()->create(['user_id' => $driver->id, 'verification_status' => 'under_review',
            'ai_check' => ['decision' => 'review', 'reasons' => ['Licence photo is blurry.'], 'documents' => [
                ['type' => 'driving_license', 'readable' => false, 'checks' => [['field' => 'name', 'found' => 'X', 'result' => 'match']], 'issues' => ['blurry']],
            ]], 'ai_checked_at' => now()]);

        $this->actingAs($admin)->get('/admin/ai-agent')
            ->assertOk()
            ->assertSee('data-ra-toggle', false)
            ->assertSee('data-rush-agent', false)
            ->assertSee('rush-agent/drawer.js', false)
            ->assertSee('Ask AI', false);
        $this->actingAs($admin)->get('/admin/drivers/'.$driver->public_id)->assertOk()->assertSee('Licence photo is blurry.');
        $this->actingAs($admin)->get('/admin/drivers')->assertOk();
    }
}
