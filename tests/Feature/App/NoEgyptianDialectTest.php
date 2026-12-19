<?php

namespace Tests\Feature\App;

use Tests\TestCase;

/**
 * Texts the apps show (API errors, push notifications, receipts) must be
 * formal Arabic — no Egyptian dialect words.
 */
class NoEgyptianDialectTest extends TestCase
{
    private const WORDS = [
        'مفيش', 'دلوقتي', 'عشان', 'علشان', 'بتاع', 'بتاعك', 'إحنا', 'احنا', 'عايز', 'عاوز',
        'ازاي', 'إزاي', 'كده', 'ده', 'اللي', 'لسه', 'مش', 'خلّص', 'كمّل', 'اتضاف', 'اتوافق',
        'ييجي', 'مستني', 'مين', 'إيه', 'شوف', 'هتدفع', 'هيدفع', 'هيتحرك', 'تاني', 'جه', 'أونلاين', 'كاش',
    ];

    public function test_app_facing_arabic_has_no_egyptian_dialect(): void
    {
        $files = array_merge(
            [base_path('lang/ar/api.php'), base_path('lang/ar/receipt.php')],
            glob(base_path('app/Business/Services/Concerns/*.php')),
            glob(base_path('app/Business/Services/*.php')),
            glob(base_path('app/Business/Auth/Providers/*.php')),
        );
        $letters = '\x{0621}-\x{064A}\x{0640}-\x{0652}';
        $pattern = '/(?<!['.$letters.'])('.implode('|', array_map('preg_quote', self::WORDS)).')(?!['.$letters.'])/u';

        $hits = [];
        foreach ($files as $file) {
            foreach (file($file) as $n => $line) {
                if (preg_match($pattern, $line, $m)) {
                    $hits[] = basename($file).':'.($n + 1).' ['.$m[1].']';
                }
            }
        }

        $this->assertSame([], $hits, 'Egyptian dialect found: '.implode(', ', $hits));
    }
}
