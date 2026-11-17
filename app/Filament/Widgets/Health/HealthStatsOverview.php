<?php

namespace App\Filament\Widgets\Health;

use App\Services\Admin\SystemHealth;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** File d'attente, tâches en échec et SMS non remis */
class HealthStatsOverview extends StatsOverviewWidget
{
    protected ?string $heading = 'File d\'attente et SMS';

    protected ?string $pollingInterval = '15s';

    protected static bool $isDiscovered = false;

    protected function getStats(): array
    {
        $health = app(SystemHealth::class);
        $queue = $health->queue();
        $failed = $health->failedJobs();
        $sms = $health->sms();

        $queueStat = $queue['pending'] === null
            ? Stat::make('File d\'attente', 'Pilote ' . $queue['driver'])->description('Suivi disponible avec QUEUE_CONNECTION=database')
            : Stat::make('File d\'attente', $queue['stalled'] ? 'Bloquée' : ($queue['pending'] ? "{$queue['pending']} en attente" : 'Vide'))
                ->description($queue['oldest_at'] ? 'Plus ancienne : ' . $queue['oldest_at']->locale('fr')->diffForHumans() : 'Aucune tâche en attente')
                ->color($queue['stalled'] ? 'danger' : 'success');

        return [
            $queueStat,
            Stat::make('Tâches en échec', $failed)
                ->description($failed ? 'Voir la liste ci-dessous' : 'Aucune')
                ->color($failed ? 'danger' : 'success'),
            Stat::make('SMS non remis (24 h)', "{$sms['failed']} / {$sms['total']}")
                ->description("{$sms['rate']} % d'échec")
                ->color($sms['alert'] ? 'danger' : 'success'),
        ];
    }
}
