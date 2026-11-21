<?php

namespace App\Filament\Resources\Users\Tables;

use App\Filament\Support\Ui;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public const ROLES = ['organizer' => 'Organisateur', 'team_manager' => 'Manager d\'équipe', 'admin' => 'Admin'];

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Nom')->searchable()->sortable(),
                TextColumn::make('phone')->label('Téléphone')->searchable()->placeholder('—')->formatStateUsing(fn ($state) => Ui::phone($state)),
                TextColumn::make('email')->label('E-mail')->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('role')->label('Rôle')->badge()->formatStateUsing(fn (string $state) => self::ROLES[$state] ?? $state),
                IconColumn::make('phone_verified_at')->label('Numéro vérifié')->boolean()->state(fn ($record) => $record->phone_verified_at !== null),
                TextColumn::make('blocked_at')->label('Statut')->badge()
                    ->state(fn ($record) => $record->blocked_at ? 'Bloqué' : 'Actif')
                    ->color(fn (string $state) => $state === 'Bloqué' ? 'danger' : 'success'),
                TextColumn::make('created_at')->label('Inscrit le')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('role')->label('Rôle')->options(self::ROLES),
                TernaryFilter::make('blocked')->label('Compte bloqué')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('blocked_at'),
                        false: fn (Builder $q) => $q->whereNull('blocked_at'),
                    ),
                TernaryFilter::make('verified')->label('Numéro vérifié')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('phone_verified_at'),
                        false: fn (Builder $q) => $q->whereNull('phone_verified_at'),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
