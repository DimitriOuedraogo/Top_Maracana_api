<?php

namespace App\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;
use UnitEnum;

/**
 * Entrée « Système » du menu (administrateur principal) : santé du système, SMS et activité,
 * présentés en onglets en haut de la page pour garder le menu court.
 */
class System extends Cluster
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-parametres';

    protected static ?string $navigationLabel = 'Système';

    protected static ?string $clusterBreadcrumb = 'Système';

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'systeme';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /** Tâches en échec : le seul signal qui mérite un badge rouge dans le menu */
    public static function getNavigationBadge(): ?string
    {
        $failed = \App\Models\FailedJob::count();

        return $failed ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Tâches en échec';
    }
}
