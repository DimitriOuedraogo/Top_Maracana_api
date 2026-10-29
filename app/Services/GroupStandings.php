<?php

namespace App\Services;

use App\Models\GameMatch;
use App\Support\MatchPresenter;
use Illuminate\Support\Facades\DB;

/**
 * Classement d'un groupe (table group_team), recalculé entièrement à partir
 * des matchs joués et de leurs buts : utilisable à la clôture comme après une correction.
 */
class GroupStandings
{
    public function recompute(string $groupId): void
    {
        $stats = [];
        foreach (DB::table('group_team')->where('group_id', $groupId)->pluck('team_id') as $teamId) {
            $stats[$teamId] = ['played' => 0, 'win' => 0, 'draws' => 0, 'losses' => 0, 'goals_for' => 0, 'goals_against' => 0];
        }

        $matches = GameMatch::with('goals')
            ->where('group_id', $groupId)
            ->where('status', 'played')
            ->get();

        foreach ($matches as $match) {
            $score = MatchPresenter::score($match);

            foreach ([[$match->home_team_id, $score['home'], $score['away']], [$match->away_team_id, $score['away'], $score['home']]] as [$teamId, $for, $against]) {
                if (!isset($stats[$teamId])) {
                    continue;
                }
                $stats[$teamId]['played']++;
                $stats[$teamId]['goals_for'] += $for;
                $stats[$teamId]['goals_against'] += $against;
                $stats[$teamId][$for > $against ? 'win' : ($for < $against ? 'losses' : 'draws')]++;
            }
        }

        foreach ($stats as $teamId => $s) {
            DB::table('group_team')->where('group_id', $groupId)->where('team_id', $teamId)->update($s + [
                'goal_difference' => $s['goals_for'] - $s['goals_against'],
                'points'          => $s['win'] * 3 + $s['draws'],
            ]);
        }
    }
}
