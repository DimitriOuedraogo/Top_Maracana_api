<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\System;
use App\Filament\Widgets\ActivityStatsOverview;
use App\Filament\Widgets\DailyActivityChart;
use App\Filament\Widgets\RecentActivity;
use App\Filament\Widgets\SmsStatsOverview;
use BackedEnum;
use Filament\Pages\Page;

/** Système › Activité : utilisateurs, tournois, SMS, courbes 30 jours, derniers événements (principal) */
class Activity extends Page
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static ?string $cluster = System::class;

    protected static ?string $slug = 'activite';

    protected static string|BackedEnum|null $navigationIcon = 'mrc-statistiques';

    protected static ?string $navigationLabel = 'Activité';

    protected static ?string $title = 'Activité';

    protected static ?int $navigationSort = 3;

    protected function getHeaderWidgets(): array
    {
        return [ActivityStatsOverview::class, SmsStatsOverview::class, DailyActivityChart::class, RecentActivity::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }
}
