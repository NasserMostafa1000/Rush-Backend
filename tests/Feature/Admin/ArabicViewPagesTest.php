<?php

namespace Tests\Feature\Admin;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Dashboard view pages in Arabic must not show English labels or codes. */
class ArabicViewPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_view_pages_have_no_english_words_in_arabic(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN, 'name' => 'مدير']);
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'name' => 'عميل']);
        $order = Order::query()->create([
            'id' => 'RSH-AR0001', 'user_id' => $customer->id, 'service_id' => 1,
            'status_id' => OrderStatus::AWAITING_DRIVER, 'total' => 10, 'subtotal' => 10,
            'payment_method' => 'card', 'payer' => 'sender', 'pickup_timing' => 'asap',
            'ordered_at' => now('UTC'),
        ]);

        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER, 'name' => 'سائق']);
        $store = User::factory()->create(['user_role_id' => UserRole::STORE, 'name' => 'متجر']);
        $pages = [
            '/admin/drivers/'.$driver->getRouteKey(),
            '/admin/stores/'.$store->getRouteKey(),
            '/admin/orders/'.$order->id,
            '/admin/users/'.$customer->getRouteKey(),
            '/admin/customers/'.$customer->getRouteKey(),
        ];
        $found = [];
        foreach ($pages as $url) {
            $html = $this->actingAs($admin)->withSession(['admin_locale' => 'ar'])->get($url);
            $this->assertSame(200, $html->status(), $url);
            $html = $html->getContent();
            // Visible label/value text only.
            preg_match_all('/<(?:label|dt|span|p|h[1-6]|button|option|div)[^>]*>\s*([^<>{}]*[A-Za-z]{3,}[^<>{}]*)\s*</u', $html, $m);
            preg_match_all('/<input(?![^>]*type="hidden")[^>]*\svalue="([^"]*[A-Za-z]{3,}[^"]*)"/u', $html, $v);
            $m[1] = array_merge($m[1], $v[1]);
            foreach ($m[1] as $t) {
                $t = trim(html_entity_decode($t));
                if ($t === '' || preg_match('/^(RSH-|عرض RSH-|Blaise|https?:|AED|Stripe|Ziina|Rush In Minutes|RUSH|Rush|Google|Apple|English|AI|OTP|IBAN|km)/u', $t) || str_contains($t, '@') || str_contains($t, 'D-INDEX') || preg_match('/^[0-9A-Z]{26}$/', $t)) {
                    continue;
                }
                $found[$url][] = $t;
            }
        }
        $this->assertSame([], array_map(fn ($a) => array_values(array_unique($a)), $found), json_encode($found, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    public function test_view_pages_have_no_arabic_words_in_english(): void
    {
        $admin = User::factory()->create(['user_role_id' => UserRole::ADMIN, 'name' => 'Boss']);
        $customer = User::factory()->create(['user_role_id' => UserRole::PERSONAL, 'name' => 'Cust']);
        $driver = User::factory()->create(['user_role_id' => UserRole::DRIVER, 'name' => 'Drv']);
        $order = Order::query()->create([
            'id' => 'RSH-EN0001', 'user_id' => $customer->id, 'service_id' => 1,
            'status_id' => OrderStatus::AWAITING_DRIVER, 'total' => 10, 'subtotal' => 10,
            'payment_method' => 'card', 'payer' => 'sender', 'ordered_at' => now('UTC'),
        ]);
        $found = [];
        foreach (['/admin/orders/'.$order->id, '/admin/users/'.$customer->getRouteKey(), '/admin/drivers/'.$driver->getRouteKey()] as $url) {
            $html = $this->actingAs($admin)->withSession(['admin_locale' => 'en'])->get($url)->getContent();
            preg_match_all('/>\s*([^<>{}]*\p{Arabic}[^<>{}]*)\s*</u', $html, $m);
            foreach ($m[1] as $t) {
                $t = trim(html_entity_decode($t));
                if ($t !== '' && $t !== 'العربية' && $t !== 'ع') {
                    $found[$url][] = $t;
                }
            }
        }
        $this->assertSame([], $found, json_encode($found, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}
