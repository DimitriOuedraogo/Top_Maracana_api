<?php

namespace App\Services\Admin;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Services\CompetitionFinisher;
use App\Services\CompetitionService;
use App\Support\MatchPresenter;
use App\Support\Money;
use App\Support\PrizeDescription;
use Illuminate\Support\Collection;

/**
 * Tout ce que l'app montre d'un Maracana (onglets Aperçu, Groupes, Phase finale, Statistiques),
 * calculé par les mêmes services que l'API : classements de group_team (GroupStandings),
 * palmarès (CompetitionFinisher), buteurs (CompetitionService), score à partir des buts (MatchPresenter).
 */
class CompetitionOverview
{
    public const ROUND_LABELS = [
        'round_of_16' => 'HUITIÈMES',
        'quarter'     => 'QUARTS',
        'semi'        => 'DEMIES',
        'third_place' => 'PETITE FINALE',
        'final'       => 'FINALE',
    ];

    public function __construct(
        private CompetitionFinisher $finisher,
        private CompetitionService $competitions
    ) {
    }

    /** Palmarès : vainqueur, finaliste, 3e, prix individuels, avec la récompense prévue */
    public function honours(Competition $competition): array
    {
        if ($competition->status !== 'finished') {
            return [];
        }

        $awards = $this->finisher->awards($competition);
        $final = GameMatch::with(['homeTeam', 'awayTeam', 'goals', 'result'])->where('competition_id', $competition->id)->where('round_type', 'final')->first();
        $runnerUp = $final && $awards['winner'] ? ($final->home_team_id === $awards['winner']['id'] ? $final->awayTeam : $final->homeTeam) : null;
        $prize = fn (string $type, ?int $rank = null) => $this->prize($competition, $type, $rank);

        return array_values(array_filter([
            $awards['winner'] ? ['icon' => '🏆', 'title' => 'Vainqueur', 'name' => $awards['winner']['name'], 'detail' => null, 'prize' => $prize('rank', 1)] : null,
            $runnerUp ? ['icon' => '🥈', 'title' => 'Finaliste', 'name' => $runnerUp->name, 'detail' => null, 'prize' => $prize('rank', 2)] : null,
            ($awards['third_place'] ?? null) ? ['icon' => '🥉', 'title' => '3e place', 'name' => $awards['third_place']['name'], 'detail' => null, 'prize' => $prize('rank', 3)] : null,
            $awards['top_scorer'] ? ['icon' => '⚽', 'title' => 'Meilleur buteur', 'name' => $awards['top_scorer']['full_name'],
                'detail' => $awards['top_scorer']['team']['name'] . ' · ' . $awards['top_scorer']['goals'] . ' buts', 'prize' => $prize('top_scorer')] : null,
            $awards['best_player'] ? ['icon' => '⭐', 'title' => 'Meilleur joueur', 'name' => $awards['best_player']['full_name'],
                'detail' => $awards['best_player']['team']['name'], 'prize' => $prize('best_player')] : null,
            $awards['best_goalkeeper'] ? ['icon' => '🧤', 'title' => 'Meilleur gardien', 'name' => $awards['best_goalkeeper']['full_name'],
                'detail' => $awards['best_goalkeeper']['team']['name'], 'prize' => $prize('best_goalkeeper')] : null,
        ]));
    }

    /** « 200 000 FCFA + Trophée » */
    private function prize(Competition $competition, string $type, ?int $rank): ?string
    {
        $prize = collect($competition->prizes)->first(fn ($p) => ($p['type'] ?? null) === $type && ($rank === null || (int) ($p['rank'] ?? 0) === $rank));
        if (!$prize) {
            return null;
        }

        return collect([!empty($prize['amount']) ? Money::fcfa($prize['amount']) : null, $prize['item'] ?? null])->filter()->implode(' + ') ?: null;
    }

    /** Tuiles de l'écran Statistiques de l'app, meilleure attaque, meilleure défense, plus large victoire */
    public function statistics(Competition $competition): array
    {
        $played = GameMatch::with(['homeTeam', 'awayTeam', 'goals', 'result'])->where('competition_id', $competition->id)->where('status', 'played')->get();
        $goals = 0;
        $teams = [];
        $biggest = null;

        foreach ($played as $match) {
            $s = MatchPresenter::score($match);
            $goals += $s['home'] + $s['away'];

            foreach ([[$match->homeTeam, $s['home'], $s['away']], [$match->awayTeam, $s['away'], $s['home']]] as [$team, $for, $against]) {
                $teams[$team->id] ??= ['team' => $team, 'for' => 0, 'against' => 0, 'played' => 0];
                $teams[$team->id]['for'] += $for;
                $teams[$team->id]['against'] += $against;
                $teams[$team->id]['played']++;
            }

            $margin = abs($s['home'] - $s['away']);
            if ($margin > 0 && ($biggest === null || $margin > $biggest['margin'])) {
                $biggest = ['margin' => $margin, 'text' => "{$match->homeTeam->name} {$s['home']} - {$s['away']} {$match->awayTeam->name}"];
            }
        }

        $cards = MatchCard::whereHas('match', fn ($q) => $q->where('competition_id', $competition->id))
            ->selectRaw('card_type, COUNT(*) as total')->groupBy('card_type')->pluck('total', 'card_type');
        $attack = collect($teams)->sortByDesc('for')->first();
        $defense = collect($teams)->sortBy(fn ($t) => $t['against'] / max(1, $t['played']))->first();

        return [
            'tiles' => [
                ['value' => $played->count(), 'label' => 'Matchs'],
                ['value' => $goals, 'label' => 'Buts'],
                ['value' => $played->count() ? number_format($goals / $played->count(), 1, ',', ' ') : '0', 'label' => 'Buts par match'],
                ['value' => $played->filter(fn ($m) => $m->result?->home_penalty_score !== null)->count(), 'label' => 'Tirs au but'],
                ['value' => (int) ($cards['yellow'] ?? 0), 'label' => 'Cartons jaunes'],
                ['value' => (int) ($cards['red'] ?? 0), 'label' => 'Cartons rouges'],
            ],
            'attack'  => $attack ? ['team' => $attack['team'], 'text' => $attack['for'] . ' buts marqués'] : null,
            'defense' => $defense ? ['team' => $defense['team'], 'text' => number_format($defense['against'] / max(1, $defense['played']), 1, ',', ' ') . ' but encaissé par match'] : null,
            'biggest' => $biggest['text'] ?? null,
            'scorers' => $this->competitions->getScorers($competition->id, 10)['scorers'],
        ];
    }

    /** Classements des groupes, dans l'ordre de l'app (points, différence de buts, buts marqués) */
    public function standings(Competition $competition): Collection
    {
        return $competition->groups()->orderBy('name')->get()->map(fn ($group) => [
            'name'  => $group->name,
            'teams' => $group->teams()->orderByPivot('goals_for', 'desc')->get(),
        ]);
    }

    /** Tableau de la phase finale : tours dans l'ordre, matchs avec score, tirs au but et vainqueur */
    public function bracket(Competition $competition): array
    {
        $matches = GameMatch::with(['homeTeam', 'awayTeam', 'goals', 'result'])
            ->where('competition_id', $competition->id)->where('round_type', '!=', 'group')
            ->orderBy('match_date')->orderBy('match_time')->get()->groupBy('round_type');

        $rounds = [];
        foreach (self::ROUND_LABELS as $round => $label) {
            if (!isset($matches[$round])) {
                continue;
            }

            $rounds[] = ['label' => $label, 'matches' => $matches[$round]->map(function (GameMatch $m) {
                $played = in_array($m->status, ['ongoing', 'played'], true);
                $s = $played ? MatchPresenter::score($m) : null;
                $p = MatchPresenter::penalties($m);
                $winner = null;
                if ($m->status === 'played' && $s) {
                    $winner = $s['home'] !== $s['away'] ? ($s['home'] > $s['away'] ? 'home' : 'away')
                        : ($p ? ($p['home'] > $p['away'] ? 'home' : 'away') : null);
                }

                return ['match' => $m, 'score' => $s, 'penalties' => $p, 'winner' => $winner];
            })->all()];
        }

        return $rounds;
    }
}
