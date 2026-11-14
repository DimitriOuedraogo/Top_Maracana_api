<?php

namespace App\Notifications;

use App\Models\Team;
use App\Support\SmsText;

/**
 * Convocation à un match programmé (premier match du tournoi, tours de phase finale).
 * « Maracana de Ouaga : Les Lions vs Les Aigles le sam 21/11 à 16h00, Stade municipal. Soyez là 30 min avant. »
 */
class ConvocationMatch extends MatchSmsNotification
{
    public function smsType(): string
    {
        return 'convocation';
    }

    protected function text(Team $team): string
    {
        $location = $this->match->competition->location ?? null;

        return $this->competitionName() . ' : ' . $this->teams() . ' le ' . self::when($this->match)
            . ($location ? ', ' . SmsText::shorten($location, self::LOCATION_MAX) : '')
            . '. Soyez là 30 min avant.';
    }
}
