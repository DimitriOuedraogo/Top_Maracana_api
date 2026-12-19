<?php

namespace App\Filament\Pages;

use App\Filament\Clusters\System;
use App\Filament\Widgets\Health\FailedJobsTable;
use App\Filament\Widgets\Health\HealthStatsOverview;
use App\Filament\Widgets\Health\SchedulerStatsOverview;
use BackedEnum;
use Filament\Pages\Page;

/** Système › Santé : file d'attente, planificateur, SMS et tâches en échec (ce qui est cassé en coulisses) */
class SystemHealth extends Page
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static ?string $cluster = System::class;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-parametres';

    protected static ?string $navigationLabel = 'Santé';

    protected static ?string $title = 'Santé du système';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'sante';

    protected function getHeaderWidgets(): array
    {
        return [
            HealthStatsOverview::class,
            SchedulerStatsOverview::class,
            FailedJobsTable::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }
}
