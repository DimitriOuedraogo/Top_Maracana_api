<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Health\FailedJobsTable;
use App\Filament\Widgets\Health\HealthStatsOverview;
use App\Filament\Widgets\Health\SchedulerStatsOverview;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** File d'attente, planificateur, SMS et tâches en échec : ce qui est cassé en coulisses */
class SystemHealth extends Page
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?string $navigationLabel = 'Santé du système';

    protected static ?string $title = 'Santé du système';

    protected static string|UnitEnum|null $navigationGroup = 'Supervision';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'sante';

    public static function getNavigationBadge(): ?string
    {
        $failed = \App\Models\FailedJob::count();

        return $failed ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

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
