<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\UserSupportActions;
use Filament\Resources\Pages\ViewRecord;

/**
 * Fiche d'un compte et actions de support. Chaque action demande confirmation et est tracée.
 */
class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;
    /** Titre : le nom (et non « Afficher … ») */
    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }


    protected function getHeaderActions(): array
    {
        return UserSupportActions::make();
    }
}
