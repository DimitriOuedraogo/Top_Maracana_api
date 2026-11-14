<?php

namespace App\Jobs;

use App\Services\Sms\AqilasDelivery;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envoi ponctuel d'un SMS par AQILAS, en file d'attente.
 * Une seule tentative (un SMS relancé serait payé deux fois) ; contenu chiffré dans la file.
 */
class SendAqilasSms implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public string $to,
        public string $text,
        public string $type = 'manual',
        public ?Model $smsable = null
    ) {
    }

    public function handle(AqilasDelivery $delivery): void
    {
        $delivery->deliver($this->to, $this->text, $this->type, $this->smsable);
    }
}
