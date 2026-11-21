<?php

namespace App\Filament\Resources\Organizers\Pages;

use App\Filament\Resources\Organizers\OrganizerResource;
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


    protected function getHeaderActions(): array
    {
        return UserSupportActions::make();
    }
}
