<?php

namespace App\Filament\Resources\Matches\Pages;

use App\Filament\Resources\Matches\MatchResource;
use App\Models\GameMatch;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListMatches extends ListRecords
{
    protected static string $resource = MatchResource::class;

    public function getTabs(): array
    {
        return [
            'live' => Tab::make('En direct')
                ->badge(GameMatch::where('status', 'ongoing')->count() ?: null)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'ongoing')),
            'today' => Tab::make('Aujourd\'hui')
                ->badge(GameMatch::whereDate('match_date', today())->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('match_date', today())->reorder('match_time')),
            'all' => Tab::make('Tous'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return GameMatch::where('status', 'ongoing')->exists() ? 'live' : 'today';
    }
}
