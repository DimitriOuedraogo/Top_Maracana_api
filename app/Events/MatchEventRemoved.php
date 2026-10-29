<?php

namespace App\Events;

/**
 * Événement supprimé : payload + event (l'événement supprimé), is_correction.
 * Canaux publics match.{id} et competition.{id} (voir MatchBroadcast).
 */
class MatchEventRemoved extends MatchBroadcast
{
}
