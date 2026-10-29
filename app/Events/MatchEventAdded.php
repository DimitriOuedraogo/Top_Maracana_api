<?php

namespace App\Events;

use App\Models\GameMatch;

/**
 * Événement ajouté (but, carton). Payload : état du match + event, is_correction,
 * et les clés historiques event_type / event_data pour les anciennes versions de l'app.
 * Canaux publics match.{id} et competition.{id} (voir MatchBroadcast).
 */
class MatchEventAdded extends MatchBroadcast
{
    public function __construct(GameMatch $match, array $event, bool $isCorrection = false)
    {
        parent::__construct($match, [
            'event'         => $event,
            'is_correction' => $isCorrection,
            'event_type'    => $event['type'] === 'goal' ? 'goal' : 'card',
            'event_data'    => array_filter([
                'player_id'   => $event['player']['id'] ?? null,
                'player_name' => $event['player']['full_name'] ?? null,
                'minute'      => $event['minute'],
                'card_type'   => $event['type'] === 'goal' ? null : ($event['type'] === 'red_card' ? 'red' : 'yellow'),
            ], fn ($v) => $v !== null),
        ]);
    }
}
