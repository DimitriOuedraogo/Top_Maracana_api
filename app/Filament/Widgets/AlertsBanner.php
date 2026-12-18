<?php

namespace App\Filament\Widgets;

use App\Filament\Support\AdminAccess;
use App\Services\Admin\SystemHealth;
use Filament\Widgets\Widget;

/** Bandeau en haut du tableau de bord : tout va bien, ou la liste des problèmes avec un lien */
class AlertsBanner extends Widget
{
    protected string $view = 'filament.widgets.alerts-banner';

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        // Administrateur Maracanas : seulement les alertes sur les Maracanas
        return ['alerts' => app(SystemHealth::class)->alerts(system: AdminAccess::isPrincipal())];
    }
}
