<?php

namespace App\Services;

use App\Jobs\NotifyCompetitionFinished;
use App\Models\Competition;
use App\Models\MatchCard;
use App\Models\MatchGoal;
use App\Models\MatchResult;
use App\Models\Player;
use App\Models\Registration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Fin de compétition : vainqueur et prix individuels.
 * Les prix sont calculés automatiquement (valeurs par défaut) ; l'organisateur peut ensuite
 * désigner le meilleur joueur et le meilleur gardien (designateAwards).
 */
class CompetitionFinisher
{
    public function groupLeaderId(string $groupId): string
    {
        return DB::table('group_team')
            ->where('group_id', $groupId)
            ->orderByDesc('points')
            ->orderByDesc('goal_difference')
            ->orderByDesc('goals_for')
            ->value('team_id');
    }

    public function finish(Competition $competition, string $winnerId, ?string $thirdPlaceId = null): void
    {
        $competition->update([
            'status'             => 'finished',
            'winner_id'          => $winnerId,
            'third_place_id'     => $thirdPlaceId,
            'top_scorer_id'      => $this->topScorerId($competition->id),
            'best_player_id'     => $this->defaultBestPlayerId($competition->id),
            'best_goalkeeper_id' => $this->defaultBestGoalkeeperId($competition->id),
        ]);

        NotifyCompetitionFinished::dispatch($competition->id)->afterCommit();
    }

    /** Après une correction d'un match d'un tournoi terminé */
    public function refreshTopScorer(Competition $competition): void
    {
        $competition->update(['top_scorer_id' => $this->topScorerId($competition->id)]);
    }

    /**
     * L'organisateur remplace le meilleur joueur et / ou le meilleur gardien (tournoi terminé,
     * joueurs inscrits pour ce Maracana, le gardien doit être gardien).
     *
     * @param array{best_player_id?: ?string, best_goalkeeper_id?: ?string} $data
     */
    public function designateAwards(string $competitionId, array $data): array
    {
        $competition = Competition::find($competitionId) ?? throw new \Exception('Compétition introuvable.', 404);

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Seul l\'organisateur peut désigner les prix.', 403);
        }
        if ($competition->status !== 'finished') {
            throw new \Exception('Les prix se désignent une fois le tournoi terminé.', 422);
        }

        $selected = $this->selectedPlayers($competition->id);

        if (!empty($data['best_player_id']) && !$selected->contains('id', $data['best_player_id'])) {
            throw new \Exception('Le meilleur joueur doit faire partie des joueurs inscrits à ce Maracana.', 422);
        }
        if (!empty($data['best_goalkeeper_id'])) {
            $goalkeeper = $selected->firstWhere('id', $data['best_goalkeeper_id'])
                ?? throw new \Exception('Le meilleur gardien doit faire partie des joueurs inscrits à ce Maracana.', 422);
            if (!$goalkeeper->is_goalkeeper) {
                throw new \Exception('Le meilleur gardien doit être un gardien de but.', 422);
            }
        }

        $competition->update(array_filter([
            'best_player_id'     => $data['best_player_id'] ?? null,
            'best_goalkeeper_id' => $data['best_goalkeeper_id'] ?? null,
        ]));

        return ['message' => 'Prix mis à jour.', 'awards' => $this->awards($competition->fresh())];
    }

    public function awards(Competition $competition): array
    {
        $competition->loadMissing(['winner', 'thirdPlace', 'topScorer.team', 'bestPlayer.team', 'bestGoalkeeper.team']);
        $team = fn ($t) => $t ? ['id' => $t->id, 'name' => $t->name, 'logo' => $t->logo] : null;
        $player = fn ($p) => $p ? ['id' => $p->id, 'full_name' => $p->full_name, 'team' => ['id' => $p->team->id, 'name' => $p->team->name]] : null;

        $topScorer = $player($competition->topScorer);
        if ($topScorer) {
            $topScorer['goals'] = $this->goalsByPlayer($competition->id)[$topScorer['id']] ?? 0;
        }

        return [
            'winner'          => $team($competition->winner),
            'third_place'     => $team($competition->thirdPlace),
            'top_scorer'      => $topScorer,
            'best_player'     => $player($competition->bestPlayer),
            'best_goalkeeper' => $player($competition->bestGoalkeeper),
        ];
    }

    // ── Calculs par défaut ────────────────────────────────────

    /** Buts marqués par joueur (sans les contre son camp ni les buts non attribués) */
    public function goalsByPlayer(string $competitionId): array
    {
        return MatchGoal::whereHas('match', fn ($q) => $q->where('competition_id', $competitionId))
            ->where('own_goal', false)
            ->whereNotNull('player_id')
            ->select('player_id', DB::raw('COUNT(*) as goals'))
            ->groupBy('player_id')
            ->pluck('goals', 'player_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    private function topScorerId(string $competitionId): ?string
    {
        $goals = $this->goalsByPlayer($competitionId);
        arsort($goals);

        return array_key_first($goals);
    }

    /** buts × 3 − jaunes − rouges × 3, parmi les joueurs inscrits */
    private function defaultBestPlayerId(string $competitionId): ?string
    {
        $goals = $this->goalsByPlayer($competitionId);
        $cards = MatchCard::whereHas('match', fn ($q) => $q->where('competition_id', $competitionId))
            ->get(['player_id', 'card_type'])->groupBy('player_id');

        return $this->selectedPlayers($competitionId)
            ->sortByDesc(fn (Player $p) => ($goals[$p->id] ?? 0) * 3
                - ($cards[$p->id] ?? collect())->where('card_type', 'yellow')->count()
                - ($cards[$p->id] ?? collect())->where('card_type', 'red')->count() * 3)
            ->first()?->id;
    }

    /** Gardien inscrit pour ce Maracana de l'équipe qui a encaissé le moins de buts */
    private function defaultBestGoalkeeperId(string $competitionId): ?string
    {
        $conceded = [];
        foreach (MatchResult::with('match')->whereHas('match', fn ($q) => $q->where('competition_id', $competitionId)->where('status', 'played'))->get() as $result) {
            $conceded[$result->match->home_team_id] = ($conceded[$result->match->home_team_id] ?? 0) + $result->away_score;
            $conceded[$result->match->away_team_id] = ($conceded[$result->match->away_team_id] ?? 0) + $result->home_score;
        }

        return $this->selectedPlayers($competitionId)
            ->where('is_goalkeeper', true)
            ->sortBy([fn ($a, $b) => ($conceded[$a->team_id] ?? 0) <=> ($conceded[$b->team_id] ?? 0), ['full_name', 'asc']])
            ->first()?->id;
    }

    /** Joueurs inscrits (sélection des inscriptions approuvées) */
    private function selectedPlayers(string $competitionId): Collection
    {
        return Registration::with('players')
            ->where('competition_id', $competitionId)
            ->where('status', 'approved')
            ->get()
            ->flatMap(fn (Registration $r) => $r->players)
            ->unique('id')
            ->values();
    }
}
