<?php

namespace App\Filament\Widgets;

use App\Filament\Support\RunsAdminActions;
use App\Services\Admin\DashboardHome;
use Filament\Widgets\Widget;

/** Accueil : salutation, tuiles d'action, chiffres clés, Maracanas à valider, alertes (rafraîchi chaque minute) */
class Home extends Widget
{
    protected string $view = 'filament.dashboard.home';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    // Affiché tout de suite (pas de chargement différé) : c'est tout le contenu de l'accueil
    protected static bool $isLazy = false;

    protected function getViewData(): array
    {
        return ['home' => app(DashboardHome::class)->build(RunsAdminActions::admin())];
    }
}
