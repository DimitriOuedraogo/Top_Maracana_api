<?php

/*
 * Numéros de téléphone acceptés (inscription, connexion, codes par SMS).
 * Un numéro est toujours enregistré au format E.164 : +22670123456.
 */
return [
    // Pays d'un numéro saisi sans indicatif (« 70 12 34 56 »)
    'default_country' => 'BF',

    // Pays autorisés. prefixes : premiers chiffres acceptés du numéro national (mobiles)
    'countries' => [
        'BF' => [
            'name'      => 'Burkina Faso',
            'dial_code' => '226',
            'length'    => 8,
            // À resserrer avec la liste de l'agrégateur : on préfère accepter un numéro inexistant que refuser un vrai client
            'prefixes'  => ['0', '5', '6', '7'],
        ],
    ],
];
