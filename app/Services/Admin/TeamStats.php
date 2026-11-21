<?php

namespace App\Services\Admin;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\Team;
use App\Support\MatchPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Statistiques d'une équipe sur tous ses tournois, et son parcours dans chacun.
 * Mêmes règles que l'app : le score vient des buts (MatchPresenter), les forfaits comptent.
 */
class TeamStats
{
    private const ROUND_ORDER = ['group' => 0, 'round_of_16' => 1, 'quarter' => 2, 'semi' => 3, 'third_place' => 3, 'final' => 4];

    private const JOURNEY = [
        'group'       => 'Phase de groupes',
        'round_of_16' => 'Huitièmes de finale',
        'quarter'     => 'Quarts de finale',
        'semi'        => 'Demi-finales',
        'third_place' => 'Petite finale',
        'final'       => 'Finaliste',
    ];

    /** Matchs de l'équipe (domicile ou extérieur) */
    public static function matches(Team $team): Builder
    {
        return GameMatch::query()->where(fn (Builder $q) => $q->where('home_team_id', $team->id)->orWhere('away_team_id', $team->id));
    }

    /** @return array{played: int, won: int, drawn: int, lost: int, goals_for: int, goals_against: int, yellow: int, red: int, competitions: int, titles: int} */
    public function summary(Team $team): array
    {
        $stats = ['played' => 0, 'won' => 0, 'drawn' => 0, 'lost' => 0, 'goals_for' => 0, 'goals_against' => 0];

        foreach (self::matches($team)->where('status', 'played')->with(['goals', 'result'])->get() as $match) {
            $score = MatchPresenter::score($match);
            [$for, $against] = $match->home_team_id === $team->id ? [$score['home'], $score['away']] : [$score['away'], $score['home']];

            $stats['played']++;
            $stats['goals_for'] += $for;
            $stats['goals_against'] += $against;
            $stats[$for > $against ? 'won' : ($for < $against ? 'lost' : 'drawn')]++;
        }

        $cards = MatchCard::where('team_id', $team->id)->selectRaw('card_type, COUNT(*) as total')->groupBy('card_type')->pluck('total', 'card_type');

        return $stats + [
            'yellow'       => (int) ($cards['yellow'] ?? 0),
            'red'          => (int) ($cards['red'] ?? 0),
            'competitions' => $team->registrations()->where('status', 'approved')->count(),
            'titles'       => Competition::where('winner_id', $team->id)->count(),
        ];
    }

    /** « Vainqueur », « 3e place », « Finaliste », « Demi-finales », « Phase de groupes », « En cours »… */
    public function journey(Team $team, Competition $competition): string
    {
        if ($competition->winner_id === $team->id) {
            return '🏆 Vainqueur';
        }
        if ($competition->third_place_id === $team->id) {
            return '🥉 3e place';
        }

        $rounds = self::matches($team)->where('competition_id', $competition->id)->pluck('round_type');
        if ($rounds->isEmpty()) {
            return match ($competition->status) {
                'ongoing', 'finished' => '—',
                default               => 'Inscriptions',
            };
        }

        $best = $rounds->sortByDesc(fn ($r) => self::ROUND_ORDER[$r] ?? 0)->first();
        $label = self::JOURNEY[$best] ?? $best;

        return $competition->status === 'finished' || $best === 'final' ? $label : "$label (en cours)";
    }

    /** Buteurs de l'équipe (joueurs retirés compris), du meilleur au moins bon */
    public function scorers(Team $team): Collection
    {
        return $team->players()->withTrashed()
            ->withCount(['goals as goals_count' => fn (Builder $q) => $q->where('own_goal', false)])
            ->get()
            ->where('goals_count', '>', 0)
            ->sortByDesc('goals_count')
            ->values();
    }
}
