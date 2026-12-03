<?php

namespace Tests\Feature\Loyalty;

use App\Business\Cache\L1Store;
use App\Business\Services\LoyaltyService;
use App\Business\Services\PaymentService;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Pages\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class LoyaltyDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        L1Store::flushMemory();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        L1Store::flushMemory();
        Cache::flush();
        parent::tearDown();
    }

    public function test_values_saved_in_dashboard_drive_the_invite_reward(): void
    {
        $this->actingAs(User::factory()->create(['user_role_id' => UserRole::ADMIN]));

        Livewire::test(PlatformSettings::class)
            ->assertFormSet(['invites_per_reward' => 3, 'min_completed_orders_for_invite' => 3])
            ->fillForm([
                'aed_per_point' => 0.25,
                'invite_reward_points' => 120,
                'invites_per_reward' => 2,
                'min_completed_orders_for_invite' => 1,
                'app_download_url' => 'https://example.com/rush.apk',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $inviter = User::factory()->create();
        foreach (['A', 'B'] as $suffix) {
            $friend = User::factory()->create(['invited_by_user_id' => $inviter->id]);
            $order = Order::query()->create([
                'id' => 'RSH-DASH0'.$suffix,
                'user_id' => $friend->id,
                'service_id' => 1,
                'status_id' => OrderStatus::PICKED_UP,
                'total' => 10,
                'subtotal' => 10,
                'ordered_at' => now('UTC'),
            ]);
            app(PaymentService::class)->transitionOrder($order, OrderStatus::DELIVERED);
        }

        $this->assertSame(120, $inviter->fresh()->loyalty_points);
        $this->assertSame(30.0, app(LoyaltyService::class)->aedForPoints(120));
    }

    public function test_invite_page_is_english_and_switches_to_arabic(): void
    {
        User::factory()->create(['invite_code' => 'SHAREME1']);

        $this->get('/i/SHAREME1')->assertOk()
            ->assertSee('<html lang="en" dir="ltr">', false)
            ->assertSee('Open app')
            ->assertSee('?lang=ar', false);
        $this->get('/i/SHAREME1?lang=ar')->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('فتح التطبيق')
            ->assertSee('?lang=en', false);
    }
}
