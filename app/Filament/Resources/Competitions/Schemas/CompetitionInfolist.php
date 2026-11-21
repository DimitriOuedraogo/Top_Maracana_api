<?php

namespace App\Filament\Resources\Competitions\Schemas;

use App\Filament\Resources\Organizers\OrganizerResource;
use App\Filament\Support\Ui;
use App\Models\Competition;
use App\Services\Admin\CompetitionOverview;
use App\Services\Admin\Timeline;
use App\Support\Money;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

/**
 * Fiche d'un Maracana, comme dans l'app : en-tête, puis onglets Aperçu (palmarès, statistiques),
 * Groupes (classements), Phase finale (tableau), Infos (réglages, récompenses), Historique.
 * Les inscriptions et les matchs sont listés sous la fiche.
 */
class CompetitionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $overview = fn () => app(CompetitionOverview::class);

        return $schema
            ->components([
                Section::make()
                    ->columns(5)
                    ->schema([
                        ImageEntry::make('poster_url')->label('')->imageHeight(110)->extraImgAttributes(['style' => 'border-radius:12px'])
                            ->visible(fn (Competition $record) => filled($record->poster_url)),
                        TextEntry::make('name')->label('Maracana')->weight('black')->size('lg')->columnSpan(2)
                            ->belowContent(fn (Competition $record) => "{$record->location} · {$record->max_teams} équipes"),
                        TextEntry::make('status')->label('Statut')->html()
                            ->formatStateUsing(fn (string $state, Competition $record) => Ui::competitionStatus($state, $record->suspended_at !== null, $record->hidden_at !== null)),
                        TextEntry::make('organizer.name')->label('Organisateur')->color('primary')
                            ->url(fn (Competition $record) => $record->organizer ? OrganizerResource::getUrl('view', ['record' => $record->organizer]) : null)
                            ->belowContent(fn (Competition $record) => Ui::phone($record->organizer?->phone)),
                    ]),

                Tabs::make('fiche')
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Aperçu')->icon('heroicon-o-star')->schema([
                            View::make('filament.competition.overview')->viewData(fn (Competition $record) => [
                                'honours' => $overview()->honours($record),
                                'stats'   => $overview()->statistics($record),
                            ]),
                        ]),
                        Tab::make('Groupes')->icon('heroicon-o-table-cells')->schema([
                            View::make('filament.competition.standings')->viewData(fn (Competition $record) => ['groups' => $overview()->standings($record)]),
                        ]),
                        Tab::make('Phase finale')->icon('heroicon-o-trophy')->schema([
                            View::make('filament.competition.bracket')->viewData(fn (Competition $record) => ['rounds' => $overview()->bracket($record)]),
                        ]),
                        Tab::make('Infos')->icon('heroicon-o-information-circle')->columns(3)->schema([
                            TextEntry::make('start_date')->label('Début')->date('d/m/Y'),
                            TextEntry::make('end_date')->label('Fin prévue')->date('d/m/Y')->placeholder('—'),
                            TextEntry::make('registration_fee')->label('Frais d\'inscription')->formatStateUsing(fn ($state) => Money::fcfa($state)),
                            TextEntry::make('players_per_team')->label('Joueurs par équipe'),
                            TextEntry::make('matches_per_day')->label('Matchs par jour'),
                            TextEntry::make('knockout_matches_per_day')->label('Matchs par jour en phase finale')->placeholder('Comme en poule'),
                            IconEntry::make('has_third_place')->label('Petite finale')->boolean(),
                            TextEntry::make('ages')->label('Âges')->state(fn (Competition $record) => $record->age_min || $record->age_max
                                ? trim(($record->age_min ? "{$record->age_min} ans" : '') . ' – ' . ($record->age_max ? "{$record->age_max} ans" : '')) : 'Tous âges'),
                            IconEntry::make('is_verified')->label('Vérifié')->boolean(),
                            TextEntry::make('prize_description')->label('Récompenses')->placeholder('Aucune')->columnSpanFull(),
                            TextEntry::make('hidden_reason')->label('Motif du masquage')->visible(fn (Competition $record) => $record->hidden_at !== null)->columnSpanFull(),
                            TextEntry::make('suspended_reason')->label('Motif de la suspension')->visible(fn (Competition $record) => $record->suspended_at !== null)->columnSpanFull(),
                        ]),
                        Tab::make('Historique')->icon('heroicon-o-clock')->schema([
                            View::make('filament.components.timeline')->viewData(fn (Competition $record) => ['events' => app(Timeline::class)->competition($record)]),
                        ]),
                    ]),
            ]);
    }
}
