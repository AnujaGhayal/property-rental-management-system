<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

Schedule::command('prms:sync-rentals')->dailyAt('00:10');
Schedule::command('prms:payment-reminders')->dailyAt('08:00');
Schedule::command('prms:expiry-reminders')->dailyAt('08:05');
Schedule::command('prms:expire-reservations')->hourly();
Schedule::command('prms:expire-approvals')->hourly();
