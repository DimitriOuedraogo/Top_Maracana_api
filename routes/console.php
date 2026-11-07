<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rappels avant le match : nécessite `php artisan schedule:work` (ou le cron de schedule:run)
Schedule::command('matches:send-reminders')->everyFiveMinutes()->withoutOverlapping();
