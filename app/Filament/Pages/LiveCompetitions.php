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
 * Maracanas en cours, en temps réel : pour chacun, ses matchs du jour (score et minute en direct)
 * et son prochain match. Rafraîchi toutes les 10 secondes.
 */
class LiveCompetitions extends Page
{
    protected string $view = 'filament.pages.live-competitions';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static ?string $navigationLabel = 'Maracanas en direct';

    protected static ?string $title = 'Maracanas en direct';

    protected static string|UnitEnum|null $navigationGroup = 'Supervision';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'en-direct';

    public static function getNavigationBadge(): ?string
    {
        $live = GameMatch::where('status', 'ongoing')->count();

        return $live ? (string) $live : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    protected function getViewData(): array
    {
        $competitions = Competition::with('organizer')
            ->where('status', 'ongoing')
            ->with(['matches' => fn ($q) => $q->with(['homeTeam', 'awayTeam', 'goals', 'forfeitWinner'])
                ->where(fn ($w) => $w->whereDate('match_date', today())->orWhere('status', 'ongoing'))
                ->orderBy('match_time')])
            ->withCount(['matches as live_count' => fn ($q) => $q->where('status', 'ongoing')])
            ->orderByDesc('live_count')->orderBy('name')
            ->get();

        $next = GameMatch::with(['homeTeam', 'awayTeam'])
            ->whereIn('competition_id', $competitions->pluck('id'))
            ->where('status', 'scheduled')
            ->whereDate('match_date', '>', today())
            ->orderBy('match_date')->orderBy('match_time')
            ->get()->groupBy('competition_id')->map->first();

        return [
            'competitions' => $competitions,
            'next'         => $next,
            'url'          => fn (Competition $c) => CompetitionResource::getUrl('view', ['record' => $c]),
        ];
    }
}
