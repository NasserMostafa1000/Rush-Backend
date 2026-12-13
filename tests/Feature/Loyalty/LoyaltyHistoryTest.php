<?php

namespace Tests\Feature\Loyalty;

use App\Business\Cache\L1Store;
use App\Business\Services\LoyaltyPointsService;
use App\Business\Services\LoyaltyService;
use App\Business\Services\PaymentService;
use App\Data\Models\AppSetting;
use App\Data\Models\LoyaltyTransaction;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LoyaltyHistoryTest extends TestCase
{
    use RefreshDatabase;

    private int $orderNumber = 100000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->flushSettingsCache();
    }

    protected function tearDown(): void
    {
        $this->flushSettingsCache();
        parent::tearDown();
    }

    /** Loyalty settings live in process memory, which outlives the test database. */
    private function flushSettingsCache(): void
    {
        L1Store::flushMemory();
        Cache::flush();
    }

    private function order(User $user, array $extra = []): Order
    {
        return Order::query()->create(array_merge([
            'id' => 'RSH-'.$this->orderNumber++,
            'user_id' => $user->id,
            'service_id' => 1,
            'status_id' => OrderStatus::PICKED_UP,
            'total' => 10,
            'subtotal' => 10,
            'ordered_at' => now('UTC'),
        ], $extra));
    }

    private function deliver(User $user, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            app(PaymentService::class)->transitionOrder($this->order($user), OrderStatus::DELIVERED);
        }
    }

    private function friend(User $inviter): User
    {
        return User::factory()->create(['invited_by_user_id' => $inviter->id]);
    }

    public function test_three_friends_with_three_orders_each_earn_admin_points(): void
    {
        app(LoyaltyService::class)->updateSettings(['invite_reward_points' => 70]);
        $inviter = User::factory()->create();
        [$a, $b, $c] = [$this->friend($inviter), $this->friend($inviter), $this->friend($inviter)];

        $this->deliver($a, 3);
        $this->deliver($b, 3);
        $this->deliver($c, 2);
        $this->assertSame(0, $inviter->fresh()->loyalty_points);

        $this->deliver($c);
        $this->assertSame(70, $inviter->fresh()->loyalty_points);

        // More orders from the same friends never pay again.
        $this->deliver($a, 4);
        $this->assertSame(70, $inviter->fresh()->loyalty_points);

        // A second group of three does.
        foreach (range(1, 3) as $i) {
            $this->deliver($this->friend($inviter), 3);
        }
        $this->assertSame(140, $inviter->fresh()->loyalty_points);
    }

    public function test_one_very_active_friend_is_not_enough(): void
    {
        $inviter = User::factory()->create();
        $this->deliver($this->friend($inviter), 9);

        $this->assertSame(0, $inviter->fresh()->loyalty_points);
    }

    public function test_own_orders_do_not_earn_points(): void
    {
        $user = User::factory()->create();
        $this->deliver($user, 6);

        $this->assertSame(0, $user->fresh()->loyalty_points);
    }

    public function test_history_lists_rewards_spending_and_progress(): void
    {
        app(LoyaltyService::class)->updateSettings(['invite_reward_points' => 70]);
        $inviter = User::factory()->create(['invite_code' => 'SHAREME1']);
        foreach (range(1, 4) as $i) {
            $this->deliver($this->friend($inviter), 3);
        }
        $this->friend($inviter);
        app(LoyaltyPointsService::class)->spend($inviter->fresh(), 15, 'RSH-SPEND1');

        Sanctum::actingAs($inviter->fresh());
        $response = $this->getJson('/api/v1/loyalty/history')
            ->assertOk()
            ->assertJsonPath('summary.balance', 55)
            ->assertJsonPath('summary.invites.current', 1)
            ->assertJsonPath('summary.invites.target', 3)
            ->assertJsonPath('summary.invites.reward_points', 70)
            ->assertJsonPath('summary.invites.orders_per_friend', 3)
            ->assertJsonPath('summary.invites.joined', 5)
            ->assertJsonCount(2, 'transactions')
            ->assertJsonPath('transactions.0.type', 'redeemed')
            ->assertJsonPath('transactions.0.points', -15)
            ->assertJsonPath('transactions.0.order_id', 'RSH-SPEND1')
            ->assertJsonPath('transactions.1.type', 'invite_reward')
            ->assertJsonPath('transactions.1.balance_after', 70);
        $this->assertStringEndsWith('/i/SHAREME1', $response->json('summary.invites.link'));
    }

    public function test_history_requires_login(): void
    {
        $this->getJson('/api/v1/loyalty/history')->assertUnauthorized();
    }

    public function test_invite_page_shows_download_and_app_link(): void
    {
        User::factory()->create(['invite_code' => 'SHAREME1']);
        AppSetting::setValue('app.download_url', 'https://example.com/rush.apk');

        $this->get('/i/shareme1')
            ->assertOk()
            ->assertSee('https://example.com/rush.apk')
            ->assertSee('rush://app/invite/SHAREME1');
        $this->get('/i/NOBODY99')->assertNotFound();
    }

    public function test_google_signup_links_the_inviter_only_for_new_accounts(): void
    {
        $inviter = User::factory()->create(['invite_code' => 'SHAREME1']);
        $payload = [
            'login_provider_name' => 'google',
            'token' => 'test:invitee-1:invitee@example.com:Friend',
            'phone' => '+971501230001',
            'user_type' => 'personal',
        ];

        $this->postJson('/api/v1/auth/register', $payload + ['invite_code' => 'shareme1'])->assertCreated();
        $user = User::query()->where('email', 'invitee@example.com')->firstOrFail();
        $this->assertSame($inviter->id, $user->invited_by_user_id);

        // An existing customer cannot be claimed by an invite link later.
        $user->forceFill(['invited_by_user_id' => null, 'created_at' => now()->subDay()])->save();
        $this->postJson('/api/v1/auth/login', $payload + ['invite_code' => 'SHAREME1'])->assertOk();
        $this->assertNull($user->fresh()->invited_by_user_id);
    }

    public function test_cancelled_order_returns_points_exactly_once(): void
    {
        $user = User::factory()->create(['loyalty_points' => 5]);
        $order = $this->order($user, [
            'status_id' => OrderStatus::AWAITING_DRIVER,
            'loyalty_points_redeemed' => 20,
        ]);

        $payments = app(PaymentService::class);
        $payments->transitionOrder($order, OrderStatus::CANCELLED);
        $payments->transitionOrder($order, OrderStatus::CANCELLED);

        $this->assertSame(25, $user->fresh()->loyalty_points);
    }

    public function test_admin_edit_is_recorded_as_adjustment(): void
    {
        $user = User::factory()->create(['loyalty_points' => 10]);
        $user->update(['loyalty_points' => 60]);

        $this->assertDatabaseHas('loyalty_transactions', [
            'user_id' => $user->id,
            'type' => LoyaltyTransaction::ADJUSTMENT,
            'points' => 50,
            'balance_after' => 60,
        ]);
    }
}
