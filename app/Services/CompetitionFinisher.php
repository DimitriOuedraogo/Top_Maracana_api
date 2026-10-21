<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\MatchCard;
use App\Models\MatchGoal;
use App\Models\MatchResult;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use Illuminate\Support\Facades\DB;

/**
 * Fin de compétition : vainqueur et récompenses individuelles.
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

    public function finish(Competition $competition, string $winnerId): void
    {
        $competitionId = $competition->id;

        // Les équipes ne sont plus liées directement à une compétition : on passe par les inscriptions
        $teamIds = Registration::where('competition_id', $competitionId)
            ->where('status', 'approved')
            ->pluck('team_id');

        // ── Meilleur buteur ───────────────────────────────────
        $topScorer = MatchGoal::whereHas('match', function ($q) use ($competitionId) {
            $q->where('competition_id', $competitionId);
        })
            ->select('player_id', DB::raw('COUNT(*) as goals'))
            ->groupBy('player_id')
            ->orderByDesc('goals')
            ->first();

        // ── Meilleur joueur ───────────────────────────────────
        $players = Player::whereIn('team_id', $teamIds)->get();

        $bestPlayerId = null;
        $bestScore = null;

        foreach ($players as $player) {
            $goals = MatchGoal::whereHas('match', function ($q) use ($competitionId) {
                $q->where('competition_id', $competitionId);
            })->where('player_id', $player->id)->count();

            $yellowCards = MatchCard::whereHas('match', function ($q) use ($competitionId) {
                $q->where('competition_id', $competitionId);
            })->where('player_id', $player->id)->where('card_type', 'yellow')->count();

            $redCards = MatchCard::whereHas('match', function ($q) use ($competitionId) {
                $q->where('competition_id', $competitionId);
            })->where('player_id', $player->id)->where('card_type', 'red')->count();

            $score = ($goals * 3) - ($yellowCards * 1) - ($redCards * 3);

            if ($bestScore === null || $score > $bestScore) {
                $bestScore = $score;
                $bestPlayerId = $player->id;
            }
        }

        // ── Meilleur gardien ──────────────────────────────────
        $teams = Team::whereIn('id', $teamIds)->get();
        $bestGoalkeeperId = null;
        $minGoalsAgainst = null;

        foreach ($teams as $team) {
            $goalsAgainstHome = MatchResult::whereHas('match', function ($q) use ($competitionId, $team) {
                $q->where('competition_id', $competitionId)
                    ->where('home_team_id', $team->id)
                    ->where('status', 'played');
            })->sum('away_score');

            $goalsAgainstAway = MatchResult::whereHas('match', function ($q) use ($competitionId, $team) {
                $q->where('competition_id', $competitionId)
                    ->where('away_team_id', $team->id)
                    ->where('status', 'played');
            })->sum('home_score');

            $totalGoalsAgainst = $goalsAgainstHome + $goalsAgainstAway;

            if ($minGoalsAgainst === null || $totalGoalsAgainst < $minGoalsAgainst) {
                $minGoalsAgainst = $totalGoalsAgainst;
                $goalkeeper = Player::where('team_id', $team->id)
                    ->where('is_goalkeeper', true)
                    ->first();
                if ($goalkeeper) {
                    $bestGoalkeeperId = $goalkeeper->id;
                }
            }
        }

        // ← Stocker tout dans la compétition
        $competition->update([
            'status' => 'finished',
            'winner_id' => $winnerId,
            'top_scorer_id' => $topScorer?->player_id,
            'best_player_id' => $bestPlayerId,
            'best_goalkeeper_id' => $bestGoalkeeperId,
        ]);
    }
}
