<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ActivityStatsOverview;
use App\Filament\Widgets\DailyActivityChart;
use App\Filament\Widgets\RecentActivity;
use App\Filament\Widgets\SmsStatsOverview;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use UnitEnum;

/** Activité de la plateforme : utilisateurs, tournois, SMS, courbes 30 jours, derniers événements (principal) */
class Activity extends BaseDashboard
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static string $routePath = 'activite';

    protected static string|BackedEnum|null $navigationIcon = 'mrc-statistiques';

    protected static ?string $navigationLabel = 'Activité';

    protected static ?string $title = 'Activité';

    protected static string|UnitEnum|null $navigationGroup = 'Supervision';

    protected static ?int $navigationSort = 3;

    public function getWidgets(): array
    {
        return [ActivityStatsOverview::class, SmsStatsOverview::class, DailyActivityChart::class, RecentActivity::class];
    }
}
