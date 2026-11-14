<?php

namespace App\Services\Sms;

use App\Exceptions\Aqilas\AqilasException;
use App\Models\SmsLog;
use App\Services\AqilasSmsService;
use App\Support\SmsText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Envoi d'un SMS par AQILAS avec sa trace dans sms_logs. Toujours appelé depuis la file d'attente
 * (job ou notification ShouldQueue), jamais pendant une requête HTTP.
 */
class AqilasDelivery
{
    public function __construct(
        private AqilasSmsService $aqilas
    ) {
    }

    /**
     * @param bool $maskCodes masquer les codes à 6 chiffres dans la trace (codes de vérification)
     * @throws AqilasException l'erreur est tracée (statut failed) puis relancée
     */
    public function deliver(string $to, string $text, string $type, ?Model $smsable = null, bool $maskCodes = false): SmsLog
    {
        $log = new SmsLog([
            'type'      => $type,
            'recipient' => $to,
            'text'      => $maskCodes ? SmsLog::maskCodes($text) : $text,
            'segments'  => SmsText::segments($text),
            'status'    => SmsLog::QUEUED,
        ]);
        $log->smsable()->associate($smsable);
        $log->save();

        try {
            $sent = $this->aqilas->send([$to], $text);
        } catch (AqilasException|\InvalidArgumentException $e) {
            $log->update(['status' => SmsLog::FAILED, 'error' => $e->getMessage(), 'response' => $e instanceof AqilasException ? $e->response : null]);
            Log::error('SMS AQILAS non envoyé', ['sms_log_id' => $log->id, 'type' => $type, 'error' => $e->getMessage()]);

            throw $e;
        }

        $log->update([
            'bulk_id'  => $sent['bulk_id'],
            'cost'     => $sent['cost'],
            'currency' => $sent['currency'],
            'status'   => SmsLog::PENDING,
            'response' => $sent['response'],
            'sent_at'  => now(),
        ]);

        return $log;
    }
}
