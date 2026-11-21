<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Models\UserSanction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Historique des sanctions du compte (lecture seule, jamais supprimé) */
class SanctionsRelationManager extends RelationManager
{
    protected static string $relationship = 'sanctions';

    protected static ?string $title = 'Sanctions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i'),
                TextColumn::make('type')->label('Sanction')->badge()
                    ->formatStateUsing(fn (string $state) => UserSanction::LABELS[$state] ?? $state)
                    ->color(fn (string $state) => $state === UserSanction::WARNING ? 'warning' : 'danger'),
                TextColumn::make('reason')->label('Motif')->wrap(),
                TextColumn::make('ends_at')->label('Jusqu\'au')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextColumn::make('state')->label('État')->state(fn (UserSanction $record) => $record->state()),
                TextColumn::make('admin.email')->label('Par')->placeholder('—'),
            ])
            ->emptyStateHeading('Aucune sanction')
            ->defaultSort('created_at', 'desc');
    }
}
