<?php

$map = [
    'UserResource' => ['users', 'user', 'people'],
    'CustomerResource' => ['customers', 'customer', 'people'],
    'StoreResource' => ['stores', 'store', 'people'],
    'DriverResource' => ['drivers', 'driver', 'people'],
    'OrderResource' => ['orders', 'order', 'operations'],
    'PromoCodeResource' => ['promo_codes', 'promo_code', 'operations'],
    'SupportTicketResource' => ['support_tickets', 'support_ticket', 'operations'],
    'PayoutRequestResource' => ['payouts', 'payout', 'finance'],
    'PaymentResource' => ['payments', 'payment', 'finance'],
    'DriverWalletResource' => ['driver_wallets', 'driver_wallet', 'finance'],
    'ServiceResource' => ['services', 'service', 'catalog'],
];

foreach ($map as $class => [$plural, $singular, $group]) {
    $path = __DIR__."/../app/Filament/Resources/{$class}.php";
    $c = file_get_contents($path);

    if (! str_contains($c, 'HasTranslatedNavigation')) {
        $c = str_replace(
            "namespace App\\Filament\\Resources;\n\n",
            "namespace App\\Filament\\Resources;\n\nuse App\\Filament\\Concerns\\HasTranslatedNavigation;\n\n",
            $c
        );

        $inject = <<<PHP
class {$class} extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return '{$plural}';
    }

    protected static function singularTranslationKey(): string
    {
        return '{$singular}';
    }

    protected static function navigationGroupKey(): string
    {
        return '{$group}';
    }

PHP;

        $c = preg_replace(
            '/class '.$class.' extends Resource\s*\{/',
            $inject,
            $c,
            1
        );
    }

    $c = preg_replace("/\n    protected static \\?string \\\$navigationGroup = '[^']*';/", '', $c);
    $c = preg_replace("/\n    protected static \\?string \\\$navigationLabel = '[^']*';/", '', $c);
    $c = preg_replace("/\n    protected static \\?string \\\$modelLabel = '[^']*';/", '', $c);
    $c = preg_replace("/\n    protected static \\?string \\\$pluralModelLabel = '[^']*';/", '', $c);

    file_put_contents($path, $c);
    echo "patched {$class}\n";
}
