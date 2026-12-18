<?php

namespace App\Filament\Resources\Organizers\Pages;

use App\Filament\Resources\Organizers\OrganizerResource;
use App\Filament\Support\AdminAccess;
use App\Filament\Support\UserSupportActions;
use Filament\Resources\Pages\ViewRecord;

class ViewOrganizer extends ViewRecord
{
    protected static string $resource = OrganizerResource::class;
    /** Titre : le nom (et non « Afficher … ») */
    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }


    /** Sanctions et support du compte : administrateur principal (l'administrateur Maracanas consulte seulement) */
    protected function getHeaderActions(): array
    {
        return AdminAccess::isPrincipal() ? UserSupportActions::make() : [];
    }
}
