<?php

namespace Tests\Feature\Order;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Printable receipt: signed link, reader's language, payer and payment status. */
class ReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $lang): string
    {
        $user = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'preferred_language' => $lang]);
        Sanctum::actingAs($user);
        $this->withHeader('Accept-Language', $lang);

        return $this->postJson('/api/v1/orders', [
            'service' => 'send a package', 'payment_method' => 'cash', 'payer' => 'receiver',
            'subtotal' => 25,
            'details' => [[
                'transportation' => 'motorcycle', 'delivery_speed' => 'standard',
                'pickup_latitude' => 25.1, 'pickup_longitude' => 55.2,
                'dropoff_latitude' => 25.11, 'dropoff_longitude' => 55.21,
                'sender_name' => 'A', 'sender_phone' => '971501111111',
                'receiver_name' => 'B', 'receiver_phone' => '971502222222',
                'inside_the_package' => 'docs',
            ]],
        ])->assertCreated()->json('order.id') ?? $this->fail('no order id');
    }

    public function test_signed_link_renders_arabic_receipt_with_payer_and_status(): void
    {
        $id = $this->order('ar');
        $url = $this->getJson("/api/v1/orders/{$id}/receipt")->assertOk()->json('receipt.download.url');

        $html = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('المستلم', $html);
        $this->assertStringContainsString('يُدفع نقداً عند التسليم', $html);
        $this->assertStringContainsString($id, $html);
    }

    public function test_link_without_signature_is_refused(): void
    {
        $id = $this->order('en');
        $this->get("/receipts/{$id}?lang=en")->assertForbidden();
    }
}
