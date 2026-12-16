<?php

namespace App\Filament\Support;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Default dashboard label for a field/column/entry/filter that has no
 * explicit ->label(): looked up in admin.fields so it follows the locale.
 */
final class AutoLabel
{
    public static function for(string $name): string
    {
        $candidates = [
            str_replace('.', '_', $name),
            Str::before($name, '.'),
            Str::afterLast($name, '.'),
            Str::before(str_replace('.', '_', $name), '_id'),
        ];
        foreach ($candidates as $key) {
            if ($key !== '' && Lang::has('admin.fields.'.$key)) {
                return __('admin.fields.'.$key);
            }
        }

        return Str::headline(Str::afterLast($name, '.'));
    }

    /** Show a stored code (card, sender, pending…) in the dashboard language. */
    public static function value(mixed $state): mixed
    {
        if (! is_string($state) || $state === '' || strlen($state) > 40) {
            return $state;
        }
        $key = 'admin.values.'.strtolower($state);

        return Lang::has($key) ? __($key) : $state;
    }
}
