<?php

namespace App\Events;

/**
 * Match clôturé : payload + next_step.
 * Canaux publics match.{id} et competition.{id} (voir MatchBroadcast).
 */
class MatchClosed extends MatchBroadcast
{
}
