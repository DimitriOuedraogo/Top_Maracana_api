<?php

namespace App\Services\Sms;

/**
 * Pilote « aqilas » des codes de vérification (SMS_DRIVER=aqilas) : envoi réel, code masqué dans sms_logs.
 */
class AqilasSmsSender implements SmsSender
{
    public function __construct(
        private AqilasDelivery $delivery
    ) {
    }

    public function send(string $to, string $text): void
    {
        $this->delivery->deliver($to, $text, 'code', null, maskCodes: true);
    }
}
