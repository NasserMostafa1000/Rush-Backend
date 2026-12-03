<?php

namespace App\Filament\Support;

use App\Business\Services\FileStorageService;
use Illuminate\Support\HtmlString;

/** Shows files uploaded from the apps inside dashboard forms. */
class UploadPreview
{
    public static function url(?string $path): ?string
    {
        return app(FileStorageService::class)->url($path);
    }

    public static function html(?string $path, string $label, string $emptyText): HtmlString|string
    {
        $url = self::url($path);
        if ($url === null) {
            return $emptyText;
        }

        $isPdf = str_ends_with(strtolower((string) $path), '.pdf');
        $content = $isPdf
            ? e($label).' (PDF)'
            : sprintf('<img src="%s" alt="%s" style="max-height:320px;border-radius:8px">', e($url), e($label));

        return new HtmlString(sprintf('<a href="%s" target="_blank" rel="noopener">%s</a>', e($url), $content));
    }
}
