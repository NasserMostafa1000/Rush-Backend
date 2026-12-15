<?php

namespace Tests\Feature\Dindex;

use App\Business\Services\Dindex\CustomerAgentToken;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerAgentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dindex.mcp_token' => 'mcp-secret', 'dindex.api_key' => 'key']);
    }

    private function tool(string $tool, array $args, array $meta)
    {
        return $this->withHeaders(['X-Dindex-Token' => 'mcp-secret'])->postJson('/api/dindex/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $args, '_meta' => $meta],
        ]);
    }

    private function meta(User $user): array
    {
        return ['dindex/customer' => CustomerAgentToken::customerId($user), 'dindex/customer-token' => CustomerAgentToken::issue($user)];
    }

    private function order(User $user): Order
    {
        return Order::query()->create([
            'id' => 'RSH-AI'.random_int(1000, 9999), 'user_id' => $user->id, 'service_id' => 1,
            'status_id' => OrderStatus::AWAITING_DRIVER, 'total' => 30, 'subtotal' => 30,
            'payment_method' => 'cash', 'ordered_at' => now('UTC'),
        ]);
    }

    public function test_a_customer_sees_only_their_own_orders(): void
    {
        $me = User::factory()->create(['user_role_id' => UserRole::STORE]);
        $other = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $mine = $this->order($me);
        $theirs = $this->order($other);

        $list = $this->tool('my_orders', [], $this->meta($me))->assertOk()->json('result.content.0.text');
        $this->assertStringContainsString($mine->id, $list);
        $this->assertStringNotContainsString($theirs->id, $list);

        $this->tool('my_order', ['order_id' => $theirs->id], $this->meta($me))
            ->assertJsonPath('result.isError', true);

        $profile = $this->tool('my_profile', [], $this->meta($me))->json('result.content.0.text');
        $this->assertStringContainsString('"store"', $profile);
    }

    public function test_a_customer_cannot_use_dashboard_tools_or_a_forged_token(): void
    {
        $me = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);

        $this->tool('list_orders', [], $this->meta($me))->assertJsonPath('result.isError', true);
        $this->tool('my_orders', [], ['dindex/customer' => CustomerAgentToken::customerId($me), 'dindex/customer-token' => 'x.y'])
            ->assertJsonPath('result.isError', true);
    }

    public function test_app_agent_endpoints_need_a_signed_in_user(): void
    {
        $this->postJson('/api/v1/agent/messages', ['message' => 'hi'])->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/v1/agent/messages', [])->assertStatus(422);
    }
}
