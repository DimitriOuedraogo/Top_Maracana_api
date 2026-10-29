<?php

namespace App\Events;

use App\Models\GameMatch;
use App\Support\MatchPresenter;

/**
 * Score modifié (but ajouté ou supprimé, clôture, tirs au but).
 * Payload : état du match + clés historiques home_team_id, away_team_id, home_score, away_score.
 * Canaux publics match.{id} et competition.{id} (voir MatchBroadcast).
 */
class ScoreUpdated extends MatchBroadcast
{
    public function __construct(GameMatch $match)
    {
        $score = MatchPresenter::score($match);

        parent::__construct($match, [
            'home_team_id' => $match->home_team_id,
            'away_team_id' => $match->away_team_id,
            'home_score'   => $score['home'],
            'away_score'   => $score['away'],
        ]);
    }
}
