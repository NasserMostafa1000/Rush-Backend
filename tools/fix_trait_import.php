<?php

$dir = __DIR__.'/../app/Filament/Resources';
$import = 'use App\\Filament\\Concerns\\HasTranslatedNavigation;';

foreach (glob($dir.'/*Resource.php') as $path) {
    $c = file_get_contents($path);
    if (! str_contains($c, 'use HasTranslatedNavigation;')) {
        continue;
    }
    if (str_contains($c, $import)) {
        echo basename($path)." ok\n";

        continue;
    }

    // Insert after namespace declaration block's first use, or right after namespace.
    if (preg_match('/^namespace App\\\\Filament\\\\Resources;\r?\n\r?\n/m', $c)) {
        $c = preg_replace(
            '/^namespace App\\\\Filament\\\\Resources;\r?\n\r?\n/m',
            "namespace App\\Filament\\Resources;\n\n{$import}\n\n",
            $c,
            1
        );
    }

    file_put_contents($path, $c);
    echo 'fixed '.basename($path)."\n";
}
