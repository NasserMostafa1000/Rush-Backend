<?php

namespace Tests\Feature\Dindex;

use App\Business\Services\Dindex\AdminAgentToken;
use App\Business\Services\Dindex\DriverDocumentCheck;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DindexIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dindex.mcp_token' => 'mcp-secret', 'dindex.api_key' => 'key', 'dindex.signing_secret' => 'whsec_test']);
    }

    private function rpc(array $body, ?string $token = 'mcp-secret')
    {
        return $this->withHeaders(array_filter(['X-Dindex-Token' => $token]))
            ->postJson('/api/dindex/mcp', ['jsonrpc' => '2.0', 'id' => 1] + $body);
    }

    private function meta(User $admin): array
    {
        return ['dindex/customer' => AdminAgentToken::customerId($admin), 'dindex/customer-token' => AdminAgentToken::issue($admin), 'dindex/idempotency-key' => 'k1'];
    }

    private function driver(string $status = DriverProfile::STATUS_UNDER_REVIEW): User
    {
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER, 'name' => 'Ahmed Ali']);
        DriverProfile::query()->create(['user_id' => $driver->id, 'verification_status' => $status, 'national_id_front_path' => 'https://files.example.com/id.jpg']);

        return $driver;
    }

    public function test_the_mcp_server_refuses_calls_without_our_token(): void
    {
        $this->rpc(['method' => 'tools/list'], null)->assertStatus(401);
        $this->rpc(['method' => 'tools/list'], 'wrong')->assertStatus(401);
    }

    public function test_it_lists_tools_with_read_only_hints(): void
    {
        $this->rpc(['method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']])
            ->assertOk()->assertJsonPath('result.protocolVersion', '2025-03-26');

        $tools = collect($this->rpc(['method' => 'tools/list'])->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertTrue($tools['list_drivers']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['approve_driver']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['cancel_order']['annotations']['destructiveHint']);

        $this->withHeaders(['X-Dindex-Token' => 'mcp-secret'])
            ->postJson('/api/dindex/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);
    }

    public function test_tools_need_a_signed_in_admin(): void
    {
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        $reply = $this->rpc(['method' => 'tools/call', 'params' => ['name' => 'dashboard_overview', 'arguments' => [], '_meta' => [
            'dindex/customer' => 'rush-admin-'.$customer->public_id, 'dindex/customer-token' => 'forged.token',
        ]]])->assertOk();
        $this->assertTrue($reply->json('result.isError'));
    }

    public function test_an_admin_can_read_and_approve_drivers_once(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $driver = $this->driver();

        $list = $this->rpc(['method' => 'tools/call', 'params' => ['name' => 'list_drivers', 'arguments' => ['status' => 'under_review'], '_meta' => $this->meta($admin)]]);
        $this->assertStringContainsString($driver->public_id, $list->json('result.content.0.text'));

        $call = ['method' => 'tools/call', 'params' => ['name' => 'approve_driver', 'arguments' => ['driver_id' => $driver->public_id], '_meta' => $this->meta($admin)]];
        $this->rpc($call)->assertOk()->assertJsonMissingPath('result.isError');
        $this->assertSame(DriverProfile::STATUS_APPROVED, $driver->driverProfile->fresh()->verification_status);

        // Same idempotency key: not run again, same answer.
        $driver->driverProfile->forceFill(['verification_status' => DriverProfile::STATUS_REJECTED])->save();
        $this->rpc($call)->assertOk();
        $this->assertSame(DriverProfile::STATUS_REJECTED, $driver->driverProfile->fresh()->verification_status);
    }

    public function test_the_ai_document_check_keeps_the_verdict_and_can_apply_it(): void
    {
        Http::fake(['agents.dindex.net/api/public/v1/verify' => Http::response([
            'decision' => 'reject', 'reasons' => ['Document 1 expired on 2026-11-30.'], 'documents' => [],
        ])]);
        $driver = $this->driver();

        app(DriverDocumentCheck::class)->run($driver->load('driverProfile'), true);

        $profile = $driver->driverProfile->fresh();
        $this->assertSame('reject', $profile->ai_check['decision']);
        $this->assertSame(DriverProfile::STATUS_REJECTED, $profile->verification_status);
        Http::assertSent(fn ($r) => $r['subject']['name'] === 'Ahmed Ali'
            && $r['documents'][0]['url'] === 'https://files.example.com/id.jpg'
            && $r->hasHeader('Authorization', 'Bearer key'));
    }

    public function test_the_agent_page_endpoints_are_for_admins_only(): void
    {
        Http::fake(['agents.dindex.net/*' => Http::response(['items' => [], 'hasMore' => false])]);
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $this->actingAs($admin)->getJson('/admin/agent/conversations')->assertOk()->assertJsonPath('hasMore', false);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'customerId=rush-admin-'.$admin->public_id));

        $this->actingAs(User::factory()->create(['user_role_id' => UserRole::PERSONAL]))
            ->getJson('/admin/agent/conversations')->assertForbidden();
    }

    public function test_signed_scheduled_task_mcp_calls_are_accepted(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $customer = AdminAgentToken::customerId($admin);
        $t = time();
        $idem = 'sched-1';
        $tool = 'create_promo_code';
        $text = implode('.', [$t, 'scheduled_task', $customer, $idem, $tool]);
        $sig = 'v1='.hash_hmac('sha256', $text, 'whsec_test');

        $reply = $this->rpc([
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => [
                    'code' => 'SCHED10',
                    'type' => 'percent',
                    'value' => 10,
                    'starts_at' => '2026-12-10',
                    'expires_at' => '2026-12-31',
                ],
                '_meta' => [
                    'dindex/customer' => $customer,
                    'dindex/initiator' => 'scheduled_task',
                    'dindex/timestamp' => $t,
                    'dindex/idempotency-key' => $idem,
                    'dindex/signature' => $sig,
                ],
            ],
        ])->assertOk();

        $this->assertFalse((bool) $reply->json('result.isError'));
        $this->assertDatabaseHas('promo_codes', ['code' => 'SCHED10']);
    }

    public function test_dindex_webhook_verifies_signature_and_notifies_admin(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        $payload = json_encode([
            'id' => 'evt_1',
            'type' => 'task.completed',
            'createdAt' => now()->toIso8601String(),
            'data' => [
                'customerId' => AdminAgentToken::customerId($admin),
                'conversationId' => 'c1',
                'message' => 'Your scheduled report is ready.',
                'taskId' => 'task_1',
            ],
        ], JSON_THROW_ON_ERROR);
        $t = (string) time();
        $sig = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, 'whsec_test');

        $this->call(
            'POST',
            '/api/dindex/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_DINDEX_SIGNATURE' => $sig,
                'HTTP_X_DINDEX_EVENT' => 'task.completed',
                'HTTP_X_DINDEX_DELIVERY' => 'del_1',
            ],
            $payload,
        )->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $admin->id,
            'title_en' => 'Scheduled task done',
        ]);

        $this->assertTrue(Cache::has('dindex:agent:inbox:'.$admin->id));
        $this->actingAs($admin)
            ->getJson(route('admin.agent.inbox'))
            ->assertOk()
            ->assertJsonPath('unread', 1)
            ->assertJsonPath('conversationId', 'c1');
        $this->actingAs($admin)
            ->postJson(route('admin.agent.inbox.ack'))
            ->assertOk()
            ->assertJsonPath('unread', 0);

        $this->call(
            'POST',
            '/api/dindex/webhook',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_DINDEX_SIGNATURE' => 't='.$t.',v1=bad',
                'HTTP_X_DINDEX_EVENT' => 'task.completed',
            ],
            $payload,
        )->assertUnauthorized();
    }
}
