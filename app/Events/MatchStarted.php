<?php

namespace App\Events;

/**
 * Match démarré (started_at = coup d'envoi).
 * Canaux publics match.{id} et competition.{id} (voir MatchBroadcast).
 */
class MatchStarted extends MatchBroadcast
{
}
