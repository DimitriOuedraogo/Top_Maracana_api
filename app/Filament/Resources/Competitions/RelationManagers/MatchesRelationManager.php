<?php

namespace App\Filament\Resources\Competitions\RelationManagers;

use App\Filament\Resources\Competitions\Tables\CompetitionsTable;
use App\Support\MatchPresenter;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Matchs de la compétition (lecture seule) */
class MatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'matches';

    protected static ?string $title = 'Matchs';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['homeTeam', 'awayTeam', 'goals', 'result']))
            ->columns([
                TextColumn::make('match_date')->label('Date')->date('d/m/Y')->sortable(),
                TextColumn::make('match_time')->label('Heure')->formatStateUsing(fn ($state) => substr((string) $state, 0, 5)),
                TextColumn::make('round_type')->label('Tour')->badge()->formatStateUsing(fn (string $state) => CompetitionsTable::ROUNDS[$state] ?? $state),
                TextColumn::make('homeTeam.name')->label('Domicile'),
                TextColumn::make('score')->label('Score')
                    ->state(fn ($record) => in_array($record->status, ['ongoing', 'played'], true)
                        ? implode(' - ', MatchPresenter::score($record)) : '—'),
                TextColumn::make('awayTeam.name')->label('Extérieur'),
                TextColumn::make('status')->label('Statut')->badge()
                    ->formatStateUsing(fn (string $state) => ['scheduled' => 'Programmé', 'ongoing' => 'En cours', 'played' => 'Joué', 'postponed' => 'Reporté'][$state] ?? $state),
            ])
            ->defaultSort('match_date');
    }
}
