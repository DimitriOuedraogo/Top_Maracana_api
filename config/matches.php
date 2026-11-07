<?php

return [
    /*
     * Accepte un résultat saisi avant la date du match (simulation de tournois).
     * Sans effet en production : le résultat y est toujours refusé avant la date.
     */
    'allow_future_results' => (bool) env('ALLOW_FUTURE_RESULTS', false),

    // Fuseau des dates et heures de match (rappels avant le match)
    'timezone' => 'Africa/Ouagadougou',
];
