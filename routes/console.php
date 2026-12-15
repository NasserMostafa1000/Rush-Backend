<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('rush:process-awaiting-driver-offers')->everyThirtySeconds();
Schedule::command('rush:cache-outbox-drain')->everyMinute();
Schedule::command('rush:purge-draft-id-docs --hours=2')->everyFifteenMinutes();
Schedule::command('rush:expire-unpaid-orders')->everyMinute()->withoutOverlapping();
