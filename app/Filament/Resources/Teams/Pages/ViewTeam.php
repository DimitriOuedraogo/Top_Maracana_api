<?php

namespace App\Filament\Resources\Teams\Pages;

use App\Filament\Resources\Teams\TeamResource;
use App\Filament\Resources\Teams\Widgets\TeamMatchesTable;
use App\Filament\Resources\Teams\Widgets\TeamScorersTable;
use Filament\Resources\Pages\ViewRecord;

class ViewTeam extends ViewRecord
{
    protected static string $resource = TeamResource::class;

    protected function getFooterWidgets(): array
    {
        return [TeamMatchesTable::class, TeamScorersTable::class];
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 1;
    }
}
