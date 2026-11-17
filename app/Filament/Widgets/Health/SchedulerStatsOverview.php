<?php

namespace App\Filament\Widgets\Health;

use App\Support\SchedulerHeartbeat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Dernier passage de chaque tâche planifiée : signale un schedule:work arrêté */
class SchedulerStatsOverview extends StatsOverviewWidget
{
    protected ?string $heading = 'Planificateur (schedule:work)';

    protected ?string $pollingInterval = '30s';

    protected static bool $isDiscovered = false;

    protected function getStats(): array
    {
        return array_map(fn (array $task) => Stat::make($task['label'], match ($task['status']) {
            'ok'       => 'OK',
            'late'     => $task['last_run'] ? 'En retard' : 'Jamais lancée',
            'disabled' => 'Désactivée',
        })
            ->description(match (true) {
                $task['status'] === 'disabled' => 'Token AQILAS non configuré',
                $task['last_run'] !== null     => 'Dernier passage : ' . $task['last_run']->locale('fr')->diffForHumans(),
                default                        => 'Lancez php artisan schedule:work',
            })
            ->color(['ok' => 'success', 'late' => 'danger', 'disabled' => 'gray'][$task['status']]), SchedulerHeartbeat::tasks());
    }
}
