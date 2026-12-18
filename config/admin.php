<?php

/*
 * Tableau de bord admin (/admin).
 */
return [
    // Google Authenticator obligatoire après e-mail + mot de passe. Désactivé pour l'instant :
    // à réactiver (ADMIN_MFA=true) avant la mise en production.
    'mfa' => (bool) env('ADMIN_MFA', false),

    // Administrateur principal : accès à tout et gestion des autres admins. Son e-mail n'est jamais
    // modifiable depuis le tableau de bord. Vide : tous les admins ont accès à tout (comme avant les rôles).
    'principal_email' => env('ADMIN_PRINCIPAL_EMAIL'),

    // E-mail aux admins qui valident (principal + administrateurs Maracanas) à chaque Maracana envoyé pour validation.
    // Envoyé par la file d'attente avec le MAIL_MAILER du .env (log tant que Gmail n'est pas configuré).
    'review_emails' => (bool) env('ADMIN_REVIEW_EMAILS', true),

    // Longueur minimale du mot de passe d'un admin (php artisan admin:create)
    'password_min_length' => (int) env('ADMIN_PASSWORD_MIN_LENGTH', 6),

    // Seuils d'alerte de la page « Santé du système » et du bandeau d'alertes
    'health' => [
        // Une tâche qui attend depuis plus longtemps : queue:work est probablement arrêté
        'queue_stalled_minutes' => 5,
        // Rappels de match non lancés depuis plus longtemps : schedule:work est probablement arrêté
        'scheduler_late_minutes' => 15,
        // SMS non remis sur 24 h : alerte à partir de ce nombre ET de ce pourcentage
        'sms_failure_min_count' => 3,
        'sms_failure_rate_percent' => 30,
    ],

    // Suivi des matchs en direct (démarrer, buts au fil du match) : désactivé dans l'app en version 1,
    // où l'organisateur saisit le résultat après le match. Le tableau de bord suit alors les résultats à saisir.
    'live_mode' => (bool) env('ADMIN_LIVE_MODE', false),

    // Match programmé dont le coup d'envoi est dépassé de plus de N minutes : « En retard »
    'late_match_minutes' => 15,

    // Inscription en attente depuis plus de N jours : signalée dans la modération
    'stale_registration_days' => 3,
];
