<?php

namespace Tests\Feature\Catalog;

use App\Data\Models\Service;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_services_include_prices_for_frontend_totals(): void
    {
        $res = $this->getJson('/api/v1/services')
            ->assertOk()
            ->assertJsonStructure([
                'services' => [
                    ['id', 'code', 'name', 'standard_price', 'rushing_time_price', 'currency'],
                ],
            ]);

        $services = collect($res->json('services'));
        $this->assertTrue($services->contains(fn ($s) => (int) $s['id'] === Service::SEND_A_PACKAGE));
        $this->assertNotNull($services->firstWhere('id', Service::SEND_A_PACKAGE)['standard_price']);
    }

    public function test_public_delivery_lookups(): void
    {
        $this->getJson('/api/v1/delivery-preferences')
            ->assertOk()
            ->assertJsonStructure(['delivery_preferences' => [['id', 'code', 'label']]]);

        $this->getJson('/api/v1/delivery-speeds')
            ->assertOk()
            ->assertJsonStructure(['delivery_speeds' => [['id', 'code', 'label']]]);

        $this->getJson('/api/v1/transportations')
            ->assertOk()
            ->assertJsonStructure([
                'transportations' => [['id', 'code', 'label', 'surcharge_price', 'currency']],
            ]);
    }

    public function test_admin_can_update_service_prices(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        Sanctum::actingAs($admin);

        $this->patchJson('/api/v1/admin/services/1', [
            'standard_price' => 18.5,
            'rushing_time_price' => 28,
        ])->assertOk()
            ->assertJsonPath('service.standard_price', '18.50')
            ->assertJsonPath('service.rushing_time_price', '18.50');
    }
}
