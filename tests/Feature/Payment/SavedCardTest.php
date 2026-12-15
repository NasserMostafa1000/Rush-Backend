<?php

namespace Tests\Feature\Payment;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\Payment;
use App\Data\Models\SavedCard;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SavedCardTest extends TestCase
{
    use RefreshDatabase;

    private function login(): User
    {
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function addCard(): array
    {
        $setup = $this->postJson('/api/v1/payment-methods/setup-intent', ['consent' => true])->assertCreated();

        return $this->postJson('/api/v1/payment-methods', ['setup_intent_id' => $setup->json('setup_intent_id')])
            ->assertCreated()->json('card');
    }

    private function cardOrder(?string $cardId): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/orders', [
            'service' => 1,
            'subtotal' => 30,
            'payment_method' => 'card',
            'saved_card_id' => $cardId,
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_preference' => 'call_on_arrival', 'delivery_speed' => 'standard',
                'pickup_latitude' => 25.2048, 'pickup_longitude' => 55.2708, 'dropoff_latitude' => 25.1972, 'dropoff_longitude' => 55.2744,
                'pickup_address' => 'Marina', 'dropoff_address' => 'Downtown', 'package_size' => 'Small',
                'sender_name' => 'Ali', 'sender_phone' => '971501111111', 'receiver_name' => 'Sara', 'receiver_phone' => '971502222222',
                'inside_the_package' => 'Docs',
            ]],
        ]);
    }

    public function test_setup_needs_consent_and_creates_one_customer(): void
    {
        $user = $this->login();
        $this->postJson('/api/v1/payment-methods/setup-intent', [])->assertStatus(422);

        $first = $this->addCard();
        $second = $this->addCard();

        $this->assertNotNull($user->fresh()->stripe_customer_id);
        $this->assertTrue($first['is_default']);
        $this->assertFalse($second['is_default']);
        $this->assertSame('4242', $first['last4']);
        $this->getJson('/api/v1/payment-methods')->assertOk()->assertJsonCount(2, 'cards');
    }

    public function test_default_can_change_and_deleting_the_default_promotes_another(): void
    {
        $this->login();
        $a = $this->addCard();
        $b = $this->addCard();

        $this->postJson("/api/v1/payment-methods/{$b['id']}/default")->assertOk()->assertJsonPath('cards.0.id', $b['id']);
        $this->deleteJson("/api/v1/payment-methods/{$b['id']}")->assertOk()
            ->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.id', $a['id'])->assertJsonPath('cards.0.is_default', true);
    }

    public function test_cards_of_another_user_cannot_be_seen_used_or_deleted(): void
    {
        $this->login();
        $theirs = $this->addCard();

        $this->login();
        $this->getJson('/api/v1/payment-methods')->assertJsonCount(0, 'cards');
        $this->deleteJson("/api/v1/payment-methods/{$theirs['id']}")->assertNotFound();
        $this->cardOrder($theirs['id'])->assertNotFound();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_setup_intent_of_another_customer_is_rejected(): void
    {
        $this->login();
        $setup = $this->postJson('/api/v1/payment-methods/setup-intent', ['consent' => true])->json('setup_intent_id');

        $this->login();
        $this->postJson('/api/v1/payment-methods', ['setup_intent_id' => $setup])->assertForbidden();
        $this->assertSame(0, SavedCard::query()->count());
    }

    public function test_order_paid_with_saved_card_is_confirmed_only_by_webhook(): void
    {
        $this->login();
        $card = $this->addCard();

        $res = $this->cardOrder($card['id'])->assertCreated()
            ->assertJsonPath('order.status', 'pending_payment')
            ->assertJsonPath('payment.saved_card_id', $card['id']);
        $payment = Payment::query()->firstOrFail();
        $this->assertSame((float) $res->json('order.total') * 100, (float) $payment->amount * 100);

        $this->postJson('/api/v1/webhooks/stripe', [
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => ['id' => $payment->stripe_payment_intent_id]],
        ])->assertOk();

        $this->assertSame(OrderStatus::AWAITING_DRIVER, (int) Order::query()->first()->status_id);
        $this->assertTrue($payment->fresh()->isPaid());
    }

    public function test_detached_webhook_removes_the_card(): void
    {
        $this->login();
        $card = $this->addCard();
        $pm = SavedCard::query()->firstOrFail()->stripe_payment_method_id;

        $this->postJson('/api/v1/webhooks/stripe', [
            'type' => 'payment_method.detached', 'data' => ['object' => ['id' => $pm]],
        ])->assertOk();
        $this->getJson('/api/v1/payment-methods')->assertJsonCount(0, 'cards');
        $this->assertNotNull($card);
    }
}
