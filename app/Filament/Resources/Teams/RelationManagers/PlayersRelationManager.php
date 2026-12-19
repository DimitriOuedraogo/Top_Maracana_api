<?php

namespace App\Filament\Resources\Teams\RelationManagers;

use App\Filament\Support\Ui;
use App\Models\Player;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Joueurs de l'équipe, anciens joueurs compris (signalés), avec buts et cartons */
class PlayersRelationManager extends RelationManager
{
    protected static string $relationship = 'players';

    protected static ?string $title = 'Joueurs';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withTrashed()->withCount([
                'goals as goals_count' => fn (Builder $q) => $q->where('own_goal', false),
                'cards as yellow_count' => fn (Builder $q) => $q->where('card_type', 'yellow'),
                'cards as red_count' => fn (Builder $q) => $q->where('card_type', 'red'),
            ]))
            ->columns([
                TextColumn::make('full_name')->label('Joueur')->searchable()->weight('bold')
                    ->description(fn (Player $record) => $record->trashed() ? 'Retiré de l\'effectif' : null),
                IconColumn::make('is_goalkeeper')->label('Gardien')->boolean(),
                TextColumn::make('birth_date')->label('Né le')->date('d/m/Y'),
                TextColumn::make('goals_count')->label('Buts')->sortable(),
                TextColumn::make('yellow_count')->label('Jaunes')->color('warning'),
                TextColumn::make('red_count')->label('Rouges')->color('danger'),
                TextColumn::make('status')->label('')->html()
                    ->state(fn (Player $record) => $record->trashed() ? Ui::pill('ANCIEN', 'var(--mrc-status-draft)') : null),
            ])
            ->defaultSort('goals_count', 'desc');
    }
}
