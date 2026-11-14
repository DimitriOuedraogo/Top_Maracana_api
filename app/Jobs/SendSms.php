<?php

namespace App\Jobs;

use App\Services\Sms\SmsSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envoi d'un SMS en file d'attente. Une seule tentative : un SMS relancé serait payé deux fois.
 */
class SendSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public string $to,
        public string $text
    ) {
    }

    public function handle(SmsSender $sender): void
    {
        $sender->send($this->to, $this->text);
    }
}
