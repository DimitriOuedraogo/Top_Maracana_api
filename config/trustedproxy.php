<?php

/*
 * Proxys dont on accepte les en-têtes X-Forwarded-* (adresse IP du client, https, domaine).
 * - « * » : tout appelant (en local derrière un tunnel ngrok, ou derrière un répartiteur de charge géré).
 * - vide : aucun. C'est le bon réglage sur le VPS, où nginx transmet la vraie adresse IP à PHP-FPM :
 *   avec « * », un client pourrait envoyer un faux X-Forwarded-For et contourner les limites par IP (SMS, connexion).
 * - sinon : liste d'adresses séparées par des virgules.
 */
return [
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
