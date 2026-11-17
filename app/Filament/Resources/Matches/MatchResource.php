<?php

namespace App\Filament\Resources\Matches;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Competitions\Tables\CompetitionsTable;
use App\Filament\Resources\Matches\Pages\ListMatches;
use App\Models\GameMatch;
use App\Support\MatchPresenter;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Matchs en direct, du jour et tous les matchs (lecture seule, rafraîchi toutes les 10 secondes) */
class MatchResource extends Resource
{
    protected static ?string $model = GameMatch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPlayCircle;

    protected static ?string $modelLabel = 'match';

    protected static ?string $navigationLabel = 'Matchs';

    protected static string|UnitEnum|null $navigationGroup = 'Supervision';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'matchs';

    public const STATUSES = ['scheduled' => 'Programmé', 'ongoing' => 'En cours', 'played' => 'Terminé', 'postponed' => 'Reporté'];

    public static function getNavigationBadge(): ?string
    {
        $live = GameMatch::where('status', 'ongoing')->count();

        return $live ? (string) $live : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Matchs en cours';
    }

    /** Match programmé dont le coup d'envoi est dépassé du délai configuré */
    public static function isLate(GameMatch $match): bool
    {
        return $match->status === 'scheduled' && $match->match_date && $match->match_time
            && $match->kickoff()->addMinutes((int) config('admin.late_match_minutes'))->isPast();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['homeTeam', 'awayTeam', 'competition', 'goals']))
            ->poll('10s')
            ->columns([
                TextColumn::make('match_date')->label('Date')->date('d/m/Y')->sortable(),
                TextColumn::make('match_time')->label('Heure')->formatStateUsing(fn ($state) => substr((string) $state, 0, 5)),
                TextColumn::make('competition.name')->label('Tournoi')->searchable()
                    ->url(fn (GameMatch $record) => CompetitionResource::getUrl('view', ['record' => $record->competition_id])),
                TextColumn::make('round_type')->label('Tour')->badge()->formatStateUsing(fn (string $state) => CompetitionsTable::ROUNDS[$state] ?? $state),
                TextColumn::make('homeTeam.name')->label('Domicile')->searchable(),
                TextColumn::make('score')->label('Score')->weight('bold')
                    ->state(fn (GameMatch $record) => in_array($record->status, ['ongoing', 'played'], true) ? implode(' - ', MatchPresenter::score($record)) : '—'),
                TextColumn::make('awayTeam.name')->label('Extérieur')->searchable(),
                TextColumn::make('minute')->label('Minute')
                    ->state(fn (GameMatch $record) => $record->currentMinute() !== null ? $record->currentMinute() . "'" : null)->placeholder('—'),
                TextColumn::make('status')->label('Statut')->badge()
                    ->state(fn (GameMatch $record) => self::isLate($record) ? 'En retard' : (self::STATUSES[$record->status] ?? $record->status))
                    ->color(fn (string $state) => match ($state) {
                        'En cours'  => 'success',
                        'En retard' => 'danger',
                        'Reporté'   => 'warning',
                        default     => 'gray',
                    }),
            ])
            ->defaultSort('match_date')
            ->filters([
                SelectFilter::make('competition_id')->label('Tournoi')->relationship('competition', 'name')->searchable()->preload(),
                SelectFilter::make('status')->label('Statut')->options(self::STATUSES),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMatches::route('/'),
        ];
    }
}
