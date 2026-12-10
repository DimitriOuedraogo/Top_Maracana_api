<?php

namespace App\Filament\Resources\Users\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Téléphones de confiance du compte (lecture seule) */
class DevicesRelationManager extends RelationManager
{
    protected static string $relationship = 'devices';

    protected static ?string $title = 'Téléphones';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Téléphone'),
                TextColumn::make('biometric_enabled_at')->label('Empreinte')->badge()
                    ->state(fn ($record) => $record->biometric_enabled_at ? 'Activée' : 'Non')
                    ->color(fn (string $state) => $state === 'Activée' ? 'success' : 'gray'),
                TextColumn::make('last_used_at')->label('Dernière utilisation')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextColumn::make('revoked_at')->label('Statut')->badge()
                    ->state(fn ($record) => $record->revoked_at ? 'Révoqué' : 'Actif')
                    ->color(fn (string $state) => $state === 'Actif' ? 'success' : 'gray'),
                TextColumn::make('created_at')->label('Ajouté le')->dateTime('d/m/Y H:i'),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
