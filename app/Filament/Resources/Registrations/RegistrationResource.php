<?php

namespace App\Filament\Resources\Registrations;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Models\Registration;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Inscriptions des équipes aux tournois (lecture seule) ; repère les demandes oubliées par l'organisateur */
class RegistrationResource extends Resource
{
    protected static ?string $model = Registration::class;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-inscriptions';

    protected static ?string $modelLabel = 'inscription';

    protected static ?string $navigationLabel = 'Inscriptions';

    /** Retiré du menu (tableau de bord simplifié) : la page reste accessible par les liens */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 2;

    public const STATUSES = ['pending' => 'En attente', 'approved' => 'Approuvée', 'rejected' => 'Refusée'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['team.manager', 'competition.organizer']))
            ->columns([
                TextColumn::make('team.name')->label('Équipe')->searchable(),
                TextColumn::make('team.manager.name')->label('Manager')->description(fn (Registration $record) => $record->team?->manager?->phone),
                TextColumn::make('competition.name')->label('Tournoi')->searchable()
                    ->url(fn (Registration $record) => CompetitionResource::getUrl('view', ['record' => $record->competition_id])),
                TextColumn::make('competition.organizer.name')->label('Organisateur')->description(fn (Registration $record) => $record->competition?->organizer?->phone),
                TextColumn::make('status')->label('Statut')->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger'][$state] ?? 'gray'),
                TextColumn::make('created_at')->label('Demandée')->dateTime('d/m/Y H:i')->sortable()
                    ->description(fn (Registration $record) => $record->created_at?->locale('fr')->diffForHumans()),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->label('Statut')->options(self::STATUSES),
                SelectFilter::make('competition_id')->label('Tournoi')->relationship('competition', 'name')->searchable()->preload(),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRegistrations::route('/'),
        ];
    }
}
