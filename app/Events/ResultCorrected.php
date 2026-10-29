<?php

namespace App\Events;

/**
 * Résultat d'un match terminé corrigé : payload + score_before, event, action.
 * Canaux publics match.{id} et competition.{id} (voir MatchBroadcast).
 */
class ResultCorrected extends MatchBroadcast
{
}
