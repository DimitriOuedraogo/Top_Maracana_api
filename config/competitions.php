<?php

/**
 * Validation des Maracanas par l'équipe Top Maracana avant publication.
 */
return [
    // Éteint : « Publier » ouvre directement les inscriptions (ancienne app). À allumer à la sortie de la nouvelle app.
    'review_required' => (bool) env('COMPETITION_REVIEW_REQUIRED', false),

    // Délai promis à l'organisateur pour la réponse de l'équipe Top Maracana (heures après l'envoi)
    'review_hours' => 24,

    // Renvois possibles après un premier refus ; au-delà, le Maracana est échoué (définitif)
    'max_resubmits' => 5,

    // Jours minimum entre l'envoi pour validation et le début du Maracana
    'min_days_before_start' => 3,

    // Brouillon supprimé après ce nombre de jours sans activité ; organisateur prévenu quelques jours avant
    'draft_ttl_days' => 10,
    'draft_warning_days' => 2,

    // Brouillons + Maracanas en attente, par organisateur
    'max_open_drafts' => 5,
];
