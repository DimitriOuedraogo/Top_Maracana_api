<?php

return [
    /*
     * Confirmation (code secret ou jeton d'appareil) des actions sensibles de l'organisateur.
     * À activer en production une fois publiée la version de l'app qui envoie
     * X-Confirm-Pin / X-Device-Token : avant, l'ancienne app recevrait 428.
     */
    'confirm_actions' => (bool) env('CONFIRM_ACTIONS', false),
];
