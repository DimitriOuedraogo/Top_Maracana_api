<?php

/*
 * Contact du support Top Maracana, renvoyé par l'API (ex. 403 account_blocked) :
 * le changer ne demande pas de nouvelle version de l'app.
 */
return [
    'phone' => env('SUPPORT_PHONE') ?: null,   // format international, ex. +22670000000
    'email' => env('SUPPORT_EMAIL') ?: null,
];
