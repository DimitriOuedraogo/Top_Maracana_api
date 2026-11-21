<?php

namespace App\Filament\Resources\Competitions\Schemas;

use App\Support\Money;
use App\Filament\Resources\Competitions\Tables\CompetitionsTable;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\Ui;
use App\Models\Competition;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CompetitionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Compétition')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')->label('Nom'),
                        TextEntry::make('location')->label('Lieu'),
                        TextEntry::make('status')->label('Statut')->html()
                            ->formatStateUsing(fn (string $state, Competition $record) => Ui::competitionStatus($state, hidden: $record->hidden_at !== null)),
                        TextEntry::make('start_date')->label('Début')->date('d/m/Y'),
                        TextEntry::make('end_date')->label('Fin prévue')->date('d/m/Y')->placeholder('—'),
                        TextEntry::make('max_teams')->label('Équipes')->suffix(' max.'),
                        TextEntry::make('registration_fee')->label('Frais d\'inscription')
                            ->formatStateUsing(fn ($state) => Money::fcfa($state)),
                        TextEntry::make('organizer.name')->label('Organisateur')
                            ->url(fn (Competition $record) => $record->organizer ? UserResource::getUrl('view', ['record' => $record->organizer]) : null),
                        TextEntry::make('organizer.phone')->label('Téléphone de l\'organisateur')->placeholder('—'),
                    ]),

                Section::make('Modération')
                    ->columns(3)
                    ->schema([
                        IconEntry::make('is_verified')->label('Vérifiée')->boolean(),
                        TextEntry::make('visibility')->label('Visibilité')->badge()
                            ->state(fn (Competition $record) => $record->hidden_at ? 'Masquée' : 'Visible')
                            ->color(fn (string $state) => $state === 'Masquée' ? 'danger' : 'success'),
                        TextEntry::make('hidden_reason')->label('Motif du masquage')->placeholder('—')
                            ->visible(fn (Competition $record) => $record->hidden_at !== null),
                    ]),
            ]);
    }
}
