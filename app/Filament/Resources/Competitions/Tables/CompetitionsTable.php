<?php

namespace App\Filament\Resources\Competitions\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CompetitionsTable
{
    public const STATUSES = [
        'draft'             => 'Brouillon',
        'registration_open' => 'Inscriptions ouvertes',
        'full'              => 'Complet',
        'ongoing'           => 'En cours',
        'finished'          => 'Terminé',
    ];

    public const ROUNDS = [
        'group'       => 'Poule',
        'round_of_16' => 'Huitième',
        'quarter'     => 'Quart',
        'semi'        => 'Demie',
        'third_place' => 'Petite finale',
        'final'       => 'Finale',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('organizer')
                ->withCount(['registrations as approved_count' => fn (Builder $q) => $q->where('status', 'approved')]))
            ->columns([
                TextColumn::make('name')->label('Compétition')->searchable()->sortable(),
                TextColumn::make('organizer.name')->label('Organisateur')->searchable()
                    ->description(fn ($record) => $record->organizer?->phone),
                TextColumn::make('status')->label('Statut')->badge()->formatStateUsing(fn (string $state) => self::STATUSES[$state] ?? $state),
                TextColumn::make('start_date')->label('Début')->date('d/m/Y')->sortable(),
                TextColumn::make('approved_count')->label('Équipes')->state(fn ($record) => "{$record->approved_count} / {$record->max_teams}"),
                TextColumn::make('registration_fee')->label('Inscription')->formatStateUsing(fn ($state) => $state ? number_format((float) $state, 0, ',', ' ') . ' XOF' : 'Gratuit'),
                IconColumn::make('is_verified')->label('Vérifiée')->boolean(),
                TextColumn::make('hidden_at')->label('Visibilité')->badge()
                    ->state(fn ($record) => $record->hidden_at ? 'Masquée' : 'Visible')
                    ->color(fn (string $state) => $state === 'Masquée' ? 'danger' : 'success'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Statut')->options(self::STATUSES),
                TernaryFilter::make('is_verified')->label('Vérifiée'),
                TernaryFilter::make('hidden')->label('Masquée')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('hidden_at'),
                        false: fn (Builder $q) => $q->whereNull('hidden_at'),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
