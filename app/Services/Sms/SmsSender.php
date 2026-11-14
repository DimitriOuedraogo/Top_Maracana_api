<?php

namespace App\Services\Sms;

/** Envoi d'un SMS. Le pilote est choisi par SMS_DRIVER (config/sms.php). */
interface SmsSender
{
    /** @param string $to numéro au format E.164 */
    public function send(string $to, string $text): void;
}
