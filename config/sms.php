<?php

/*
 * Envoi des codes par SMS. Chaque SMS est payant : les limites ci-dessous sont des protections, pas des options.
 */
return [
    // log : écrit le SMS dans storage/logs/laravel.log et n'envoie rien
    'driver' => env('SMS_DRIVER', 'log'),

    // Texte en ASCII : un seul SMS de 160 caractères au plus
    'message' => 'Maracana : votre code est :code. Valable :minutes min. Ne le partagez pas.',

    // Validité d'un code reçu par SMS
    'code_ttl_minutes' => 15,

    // Délai minimum entre deux SMS vers le même numéro, tous motifs confondus
    'resend_after_seconds' => 120,

    // SMS par numéro sur 24 h glissantes, tous motifs confondus
    'per_phone_per_day' => 3,
 
    // Demandes de SMS par adresse IP sur 1 h glissante (attention : beaucoup d'abonnés mobiles partagent une IP)
    'per_ip_per_hour' => (int) env('SMS_PER_IP_PER_HOUR', 10),
 
    // Plafond global de SMS envoyés par jour : au-delà, 503 sms_unavailable et alerte dans le journal
    'daily_limit' => (int) env('SMS_DAILY_LIMIT', 300),

    // Notifications par SMS aux managers (payantes, en plus des push gratuits) : désactivées par défaut
    'notifications' => [
        'convocation' => (bool) env('SMS_NOTIFY_CONVOCATION', false),
        'reminder'    => (bool) env('SMS_NOTIFY_REMINDER', false),
        'result'      => (bool) env('SMS_NOTIFY_RESULT', false),
    ],
];
         