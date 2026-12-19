<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Models\Competition;
use App\Models\GameMatch;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Matchs du jour de chaque Maracana en cours, rafraîchis toutes les 10 secondes.
 * Version 1 de l'app (admin.live_mode = false) : l'organisateur saisit le résultat après le match ;
 * la page met en avant les résultats à saisir (y compris ceux des jours passés).
 * Version 2 (live_mode = true) : matchs en direct, score et minute.
 */
class LiveCompetitions extends Page
{
    protected string $view = 'filament.pages.live-competitions';

    protected static string|BackedEnum|null $navigationIcon = 'mrc-calendrier';

    /** Retiré du menu (tableau de bord simplifié) : la page reste accessible par les liens */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'matchs-du-jour';

    public static function liveMode(): bool
    {
        return (bool) config('admin.live_mode');
    }

    public static function getNavigationLabel(): string
    {
        return self::liveMode() ? 'Maracanas en direct' : 'Matchs du jour';
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    /** Version 1 : résultats en retard ; version 2 : matchs en cours */
    public static function getNavigationBadge(): ?string
    {
        $count = self::liveMode() ? GameMatch::where('status', 'ongoing')->count() : GameMatch::awaitingResult()->count();

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return self::liveMode() ? 'danger' : 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return self::liveMode() ? 'Matchs en cours' : 'Résultats à saisir';
    }

    protected function getViewData(): array
    {
        $late = GameMatch::awaitingResult()->pluck('id');

        $competitions = Competition::with('organizer')
            ->where('status', 'ongoing')
            ->with(['matches' => fn ($query) => $query->with(['homeTeam', 'awayTeam', 'goals', 'forfeitWinner'])
                ->where(fn ($query) => $query->whereDate('match_date', today(config('matches.timezone')))
                    ->orWhere('status', 'ongoing')
                    ->orWhereIn('id', $late))
                ->orderBy('match_date')->orderBy('match_time')])
            ->withCount(['matches as live_count' => fn ($query) => $query->where('status', 'ongoing')])
            ->withCount(['matches as late_count' => fn ($query) => $query->whereIn('id', $late)])
            ->orderByDesc(self::liveMode() ? 'live_count' : 'late_count')->orderBy('name')
            ->get();

        $next = GameMatch::with(['homeTeam', 'awayTeam'])
            ->whereIn('competition_id', $competitions->pluck('id'))
            ->where('status', 'scheduled')
            ->whereDate('match_date', '>', today(config('matches.timezone')))
            ->orderBy('match_date')->orderBy('match_time')
            ->get()->groupBy('competition_id')->map->first();

        return [
            'competitions' => $competitions,
            'next'         => $next,
            'liveMode'     => self::liveMode(),
            'today'        => today(config('matches.timezone'))->toDateString(),
            'url'          => fn (Competition $c) => CompetitionResource::getUrl('view', ['record' => $c]),
        ];
    }
}
