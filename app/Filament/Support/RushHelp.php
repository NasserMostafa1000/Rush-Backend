<?php

namespace App\Filament\Support;

final class RushHelp
{
    public static function tooltip(string $en, string $ar): string
    {
        return "EN: {$en}\nAR: {$ar}";
    }
}
