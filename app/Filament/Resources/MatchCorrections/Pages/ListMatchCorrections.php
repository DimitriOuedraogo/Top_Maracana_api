<?php

namespace App\Filament\Resources\MatchCorrections\Pages;

use App\Filament\Resources\MatchCorrections\MatchCorrectionResource;
use App\Filament\Widgets\Moderation\TopCorrectors;
use Filament\Resources\Pages\ListRecords;

class ListMatchCorrections extends ListRecords
{
    protected static string $resource = MatchCorrectionResource::class;

    protected function getHeaderWidgets(): array
    {
        return [TopCorrectors::class];
    }
}
