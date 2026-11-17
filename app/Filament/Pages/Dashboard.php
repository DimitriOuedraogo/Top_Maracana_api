<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ActivityStatsOverview;
use App\Filament\Widgets\AlertsBanner;
use App\Filament\Widgets\DailyActivityChart;
use App\Filament\Widgets\RecentActivity;
use App\Filament\Widgets\SmsStatsOverview;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * Tableau de bord : alertes, indicateurs, courbes, activité récente.
 * Liste explicite : les widgets de la page « Santé du système » n'y apparaissent pas.
 */
class Dashboard extends BaseDashboard
{
    public function getWidgets(): array
    {
        return [
            AlertsBanner::class,
            ActivityStatsOverview::class,
            SmsStatsOverview::class,
            DailyActivityChart::class,
            RecentActivity::class,
        ];
    }
}
