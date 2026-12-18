<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Support\SchedulerHeartbeat;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rappels avant le match : nécessite `php artisan schedule:work` (ou le cron de schedule:run)
Schedule::command('matches:send-reminders')->everyFiveMinutes()->withoutOverlapping()
    ->after(fn () => SchedulerHeartbeat::record('matches:send-reminders'));

// Validation des Maracanas : refus automatique (date arrivée), brouillons abandonnés prévenus puis supprimés
Schedule::command('competitions:review-maintenance')->hourly()->withoutOverlapping()->when(fn () => (bool) config('competitions.review_required'))
    ->after(fn () => SchedulerHeartbeat::record('competitions:review-maintenance'));

// AQILAS : statuts de remise et crédit, seulement quand le token est configuré
Schedule::command('aqilas:sync-statuses')->everyTenMinutes()->withoutOverlapping()->when(fn () => filled(config('services.aqilas.token')))
    ->after(fn () => SchedulerHeartbeat::record('aqilas:sync-statuses'));
Schedule::command('aqilas:credit')->hourly()->when(fn () => filled(config('services.aqilas.token')))
    ->after(fn () => SchedulerHeartbeat::record('aqilas:credit'));
