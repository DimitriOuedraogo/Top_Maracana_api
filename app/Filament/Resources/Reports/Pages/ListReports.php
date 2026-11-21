<?php

namespace App\Filament\Resources\Reports\Pages;

use App\Filament\Resources\Reports\ReportResource;
use App\Models\Report;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListReports extends ListRecords
{
    protected static string $resource = ReportResource::class;

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('À traiter')
                ->badge(Report::where('status', Report::OPEN)->count() ?: null)->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', Report::OPEN)),
            'resolved' => Tab::make('Traités')->modifyQueryUsing(fn (Builder $query) => $query->where('status', Report::RESOLVED)),
            'dismissed' => Tab::make('Rejetés')->modifyQueryUsing(fn (Builder $query) => $query->where('status', Report::DISMISSED)),
            'all' => Tab::make('Tous'),
        ];
    }
}
