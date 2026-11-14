<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/** Pilote « log » : écrit le SMS dans storage/logs/laravel.log, n'envoie rien. */
class LogSmsSender implements SmsSender
{
    public function send(string $to, string $text): void
    {
        Log::info("SMS non envoyé (pilote log) → $to : $text");
    }
}
