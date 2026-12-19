<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Home;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Accueil, sur le modèle de l'accueil de l'app (design system v2) : salutation, tuiles d'action,
 * chiffres clés, Maracanas à valider. Les courbes et l'activité récente sont sur la page « Activité ».
 */
class Dashboard extends BaseDashboard
{
    protected static string|BackedEnum|null $navigationIcon = 'mrc-accueil';

    protected static ?string $navigationLabel = 'Accueil';

    protected static ?string $title = 'Accueil';

    /** La salutation de l'accueil remplace le titre de la page */
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getWidgets(): array
    {
        return [Home::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
