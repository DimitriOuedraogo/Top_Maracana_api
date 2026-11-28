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

    /** Version 1 de l'app : « Résultats à saisir » ; version 2 (admin.live_mode) : « En direct » */
    public function getTabs(): array
    {
        $first = config('admin.live_mode')
            ? ['live' => Tab::make('En direct')
                ->badge(GameMatch::where('status', 'ongoing')->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'ongoing'))]
            : ['late' => Tab::make('Résultats à saisir')
                ->badge(GameMatch::awaitingResult()->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->awaitingResult()->reorder('match_date')->orderBy('match_time'))];

        return $first + [
            'today' => Tab::make('Aujourd\'hui')
                ->badge(GameMatch::whereDate('match_date', today(config('matches.timezone')))->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('match_date', today(config('matches.timezone')))->reorder('match_time')),
            'all' => Tab::make('Tous'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        if (config('admin.live_mode')) {
            return GameMatch::where('status', 'ongoing')->exists() ? 'live' : 'today';
        }

        return GameMatch::awaitingResult()->exists() ? 'late' : 'today';
    }
}
