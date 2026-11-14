<?php

namespace App\Console\Commands;

use App\Exceptions\Aqilas\AqilasException;
use App\Services\AqilasSmsService;
use Illuminate\Console\Command;

/**
 * Demande la création d'un Sender ID (nom d'expéditeur des SMS), validé ensuite manuellement par AQILAS.
 */
class AqilasSenderId extends Command
{
    protected $signature = 'aqilas:sender-id {senderid : 3 à 11 caractères, ex. MARACANA}';

    protected $description = 'Demande la création d\'un Sender ID chez AQILAS';

    public function handle(AqilasSmsService $aqilas): int
    {
        try {
            $this->info($aqilas->createSenderId($this->argument('senderid')));
        } catch (AqilasException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->line('Une fois validé par AQILAS, renseignez AQILAS_SENDER_ID dans le .env.');

        return self::SUCCESS;
    }
}
