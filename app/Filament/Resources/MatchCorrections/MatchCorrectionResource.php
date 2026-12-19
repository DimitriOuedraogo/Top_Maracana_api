<?php

namespace App\Filament\Resources\MatchCorrections;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\MatchCorrections\Pages\ListMatchCorrections;
use App\Filament\Support\AdminAccess;
use App\Models\MatchCorrection;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Résultats corrigés après coup par les organisateurs (lecture seule) : repérer les abus */
class MatchCorrectionResource extends Resource
{
    protected static ?string $model = MatchCorrection::class;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-resultat';

    protected static ?string $modelLabel = 'correction';

    protected static ?string $navigationLabel = 'Corrections de résultats';

    /** Retiré du menu (tableau de bord simplifié) : la page reste accessible par les liens */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'corrections';

    public const ACTIONS = [
        'event_added'     => 'Événement ajouté',
        'event_removed'   => 'Événement supprimé',
        'result_replaced' => 'Résultat remplacé',
    ];

    private static function score(?array $score): string
    {
        return $score ? ($score['home'] ?? '?') . ' - ' . ($score['away'] ?? '?') : '—';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['match.homeTeam', 'match.awayTeam', 'match.competition', 'user']))
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('user.name')->label('Par')->placeholder('Compte supprimé')
                    ->url(fn (MatchCorrection $record) => AdminAccess::userUrl($record->user_id)),
                TextColumn::make('match')->label('Match')
                    ->state(fn (MatchCorrection $record) => ($record->match?->homeTeam?->name ?? '?') . ' vs ' . ($record->match?->awayTeam?->name ?? '?')),
                TextColumn::make('match.competition.name')->label('Tournoi')
                    ->url(fn (MatchCorrection $record) => $record->match ? CompetitionResource::getUrl('view', ['record' => $record->match->competition_id]) : null),
                TextColumn::make('action')->label('Correction')->badge()->formatStateUsing(fn (string $state) => self::ACTIONS[$state] ?? $state),
                TextColumn::make('scores')->label('Score avant → après')
                    ->state(fn (MatchCorrection $record) => self::score($record->score_before) . '  →  ' . self::score($record->score_after))
                    ->color(fn (MatchCorrection $record) => $record->score_before !== $record->score_after ? 'danger' : null),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('user_id')->label('Organisateur')
                    ->relationship('user', 'name', fn ($query) => $query->whereHas('corrections'))->searchable()->preload(),
                SelectFilter::make('action')->label('Correction')->options(self::ACTIONS),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMatchCorrections::route('/'),
        ];
    }
}
