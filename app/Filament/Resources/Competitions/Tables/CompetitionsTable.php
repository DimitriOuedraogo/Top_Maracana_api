<?php

namespace App\Filament\Resources\Competitions\Tables;

use App\Support\Money;
use App\Filament\Support\Ui;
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
        'pending_review'    => 'En attente de validation',
        'registration_open' => 'Inscriptions ouvertes',
        'full'              => 'Complet',
        'ongoing'           => 'En cours',
        'finished'          => 'Terminé',
        'failed'            => 'Échoué',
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
                    ->description(fn ($record) => Ui::phone($record->organizer?->phone)),
                TextColumn::make('status')->label('Statut')->html()
                    ->formatStateUsing(fn (string $state, $record) => Ui::competitionStatus($state, $record->suspended_at !== null, $record->hidden_at !== null, $record->rejected_at !== null)),
                TextColumn::make('start_date')->label('Début')->date('d/m/Y')->sortable(),
                // En attente de validation : réponse promise sous 24 h, en rouge une fois dépassée
                TextColumn::make('review_due')->label('Répondre avant')->placeholder('—')
                    ->state(fn ($record) => $record->reviewDueAt()?->format('d/m H:i'))
                    ->color(fn ($record) => $record->isReviewOverdue() ? 'danger' : 'warning')
                    ->weight(fn ($record) => $record->isReviewOverdue() ? 'bold' : null)
                    ->description(fn ($record) => $record->isReviewOverdue() ? 'En retard' : null),
                TextColumn::make('approved_count')->label('Équipes')->state(fn ($record) => "{$record->approved_count} / {$record->max_teams}"),
                TextColumn::make('registration_fee')->label('Inscription')->formatStateUsing(fn ($state) => Money::fcfa($state)),
                IconColumn::make('is_verified')->label('Vérifiée')->boolean(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Statut')->options(self::STATUSES),
                TernaryFilter::make('is_verified')->label('Vérifiée'),
                TernaryFilter::make('hidden')->label('Masquée')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('hidden_at'),
                        false: fn (Builder $query) => $query->whereNull('hidden_at'),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
