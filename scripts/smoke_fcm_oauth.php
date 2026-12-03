<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$svc = app(App\Business\Services\FcmPushService::class);
$ref = new ReflectionClass($svc);
$method = $ref->getMethod('accessToken');
$method->setAccessible(true);

try {
    $token = $method->invoke($svc);
    echo 'oauth_ok len='.strlen($token).PHP_EOL;
    echo 'fake='.($svc->isFake() ? '1' : '0').PHP_EOL;
} catch (Throwable $e) {
    echo 'oauth_fail: '.$e->getMessage().PHP_EOL;
    exit(1);
}
