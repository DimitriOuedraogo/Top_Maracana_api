<?php

/*
 * Tableau de bord admin (/admin).
 */
return [
    // Google Authenticator obligatoire après e-mail + mot de passe. Désactivé pour l'instant :
    // à réactiver (ADMIN_MFA=true) avant la mise en production.
    'mfa' => (bool) env('ADMIN_MFA', false),

    // Longueur minimale du mot de passe d'un admin (php artisan admin:create)
    'password_min_length' => (int) env('ADMIN_PASSWORD_MIN_LENGTH', 6),
];
