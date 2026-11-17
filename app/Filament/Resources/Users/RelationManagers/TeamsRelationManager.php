<?php

namespace App\Filament\Resources\Users\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Équipes dont il est le manager (lecture seule) */
class TeamsRelationManager extends RelationManager
{
    protected static string $relationship = 'teams';

    protected static ?string $title = 'Équipes';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('players'))
            ->columns([
                TextColumn::make('name')->label('Équipe')->searchable(),
                TextColumn::make('players_count')->label('Joueurs'),
                TextColumn::make('created_at')->label('Créée le')->dateTime('d/m/Y'),
            ]);
    }
}
