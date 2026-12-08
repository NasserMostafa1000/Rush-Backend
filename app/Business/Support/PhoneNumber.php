<?php

namespace App\Business\Support;

/** Phone numbers as typed in the apps, made comparable. */
class PhoneNumber
{
    /** Digits with the UAE code: "050 123 4567", "+971501234567" and "00971…" all give 971501234567. */
    public static function uae(string $raw): string
    {
        $digits = (string) preg_replace('/\D+/', '', $raw);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        $digits = ltrim($digits, '0');
        if (strlen($digits) === 9 && $digits[0] === '5') {
            $digits = '971'.$digits;
        }

        return $digits;
    }
}
