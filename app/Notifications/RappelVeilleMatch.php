<?php

namespace App\Notifications;

use App\Models\Team;

/**
 * Rappel la veille d'un match (envoyé avec le rappel push de 18h).
 * « Rappel : demain à 16h00, Les Lions vs Les Aigles (Maracana de Ouaga). Bonne chance ! »
 */
class RappelVeilleMatch extends MatchSmsNotification
{
    public function smsType(): string
    {
        return 'reminder';
    }

    protected function text(Team $team): string
    {
        return 'Rappel : demain à ' . str_replace(':', 'h', substr((string) $this->match->match_time, 0, 5))
            . ', ' . $this->teams() . ' (' . $this->competitionName() . '). Bonne chance !';
    }
}
