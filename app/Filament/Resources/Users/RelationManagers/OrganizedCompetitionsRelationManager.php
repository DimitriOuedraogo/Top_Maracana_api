<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Competitions\Tables\CompetitionsTable;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Compétitions dont il est l'organisateur (lecture seule) */
class OrganizedCompetitionsRelationManager extends RelationManager
{
    protected static string $relationship = 'organizedCompetitions';

    protected static ?string $title = 'Compétitions organisées';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Compétition')->searchable(),
                TextColumn::make('status')->label('Statut')->html()
                    ->formatStateUsing(fn (string $state, $record) => \App\Filament\Support\Ui::competitionStatus($state, hidden: $record->hidden_at !== null)),
                TextColumn::make('registration_fee')->label('Inscription')->formatStateUsing(fn ($state) => \App\Support\Money::fcfa($state)),
                TextColumn::make('start_date')->label('Début')->date('d/m/Y'),
            ])
            ->recordUrl(fn ($record) => CompetitionResource::getUrl('view', ['record' => $record]))
            ->defaultSort('created_at', 'desc');
    }
}
