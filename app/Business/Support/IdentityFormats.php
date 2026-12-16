<?php

namespace App\Business\Support;

/** Emirates ID and IBAN normalisation + checks. */
final class IdentityFormats
{
    public static function digits(?string $v): string
    {
        return preg_replace('/\D+/', '', (string) $v) ?? '';
    }

    /** Emirates ID: 15 digits starting with 784 (784-YYYY-NNNNNNN-C). */
    public static function isEmiratesId(?string $v): bool
    {
        return (bool) preg_match('/^784\d{12}$/', self::digits($v));
    }

    public static function formatEmiratesId(string $v): string
    {
        $d = self::digits($v);

        return substr($d, 0, 3).'-'.substr($d, 3, 4).'-'.substr($d, 7, 7).'-'.substr($d, 14, 1);
    }

    public static function compactIban(?string $v): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $v) ?? '');
    }

    /** ISO 13616 IBAN (mod-97). UAE IBANs are AE + 21 digits. */
    public static function isIban(?string $v): bool
    {
        $iban = self::compactIban($v);
        if (! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }
        if (str_starts_with($iban, 'AE') && ! preg_match('/^AE\d{21}$/', $iban)) {
            return false;
        }
        $moved = substr($iban, 4).substr($iban, 0, 4);
        $numeric = '';
        foreach (str_split($moved) as $ch) {
            $numeric .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }
        $rem = 0;
        foreach (str_split($numeric, 7) as $chunk) {
            $rem = (int) (($rem.$chunk) % 97);
        }

        return $rem === 1;
    }
}
