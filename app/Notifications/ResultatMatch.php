<?php

namespace App\Notifications;

use App\Models\GameMatch;
use App\Models\Team;
use App\Support\MatchPresenter;
use App\Support\SmsText;

/**
 * Résultat d'un match, avec le prochain match de l'équipe s'il est déjà programmé.
 * « Maracana de Ouaga : Les Lions 2-1 Les Aigles. Prochain match : sam 28/11 à 16h00. »
 */
class ResultatMatch extends MatchSmsNotification
{
    public function smsType(): string
    {
        return 'result';
    }

    protected function text(Team $team): string
    {
        $this->match->loadMissing(['homeTeam', 'awayTeam', 'competition', 'goals', 'result']);
        $score = MatchPresenter::score($this->match);
        $penalties = MatchPresenter::penalties($this->match);

        $text = $this->competitionName() . ' : '
            . SmsText::shorten($this->match->homeTeam->name, self::TEAM_MAX) . " {$score['home']}-{$score['away']} "
            . SmsText::shorten($this->match->awayTeam->name, self::TEAM_MAX)
            . ($penalties ? " (tab {$penalties['home']}-{$penalties['away']})" : '') . '.';

        $next = GameMatch::where('competition_id', $this->match->competition_id)
            ->where('status', 'scheduled')
            ->where(fn ($q) => $q->where('home_team_id', $team->id)->orWhere('away_team_id', $team->id))
            ->whereNotNull('match_date')
            ->orderBy('match_date')->orderBy('match_time')
            ->first();

        return $next ? $text . ' Prochain match : ' . self::when($next) . '.' : $text;
    }
}
