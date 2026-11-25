<?php

namespace Tests\Feature\Support;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_create_and_list_support_tickets(): void
    {
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/v1/support/tickets', [
            'issue_type' => 'account',
            'subject' => 'Need help',
            'description' => 'I cannot update my profile photo.',
        ])->assertCreated()
            ->assertJsonPath('ticket.status', 'open')
            ->assertJsonPath('ticket.issue_type', 'account');

        $ticketId = $created->json('ticket.id');
        $this->assertMatchesRegularExpression('/^RST-[A-Z0-9]{6}$/', $ticketId);

        $this->getJson('/api/v1/support/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'tickets');

        $this->getJson('/api/v1/support/tickets/'.$ticketId)
            ->assertOk()
            ->assertJsonPath('ticket.id', $ticketId);

        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN]);
        Sanctum::actingAs($admin);
        $this->patchJson('/api/v1/admin/support/tickets/'.$ticketId, [
            'status' => 'resolved',
            'admin_note' => 'Fixed on our side.',
        ])->assertOk()
            ->assertJsonPath('ticket.status', 'resolved');
    }

    public function test_device_token_register_and_unregister(): void
    {
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/device-tokens', [
            'token' => 'fcm-token-abc',
            'platform' => 'android',
            'device_name' => 'Pixel',
        ])->assertCreated()
            ->assertJsonPath('device_token.token', 'fcm-token-abc');

        $this->deleteJson('/api/v1/auth/device-tokens', [
            'token' => 'fcm-token-abc',
        ])->assertOk()
            ->assertJsonPath('deleted', true);
    }
}
