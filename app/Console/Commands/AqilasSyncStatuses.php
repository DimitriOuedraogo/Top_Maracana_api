<?php

namespace App\Console\Commands;

use App\Exceptions\Aqilas\AqilasException;
use App\Models\SmsLog;
use App\Services\AqilasSmsService;
use Illuminate\Console\Command;

/**
 * Met à jour le statut de remise des SMS encore en attente (envoyés depuis moins de 48 h).
 * Planifiée toutes les 10 minutes quand le token est configuré (routes/console.php).
 */
class AqilasSyncStatuses extends Command
{
    private const WINDOW_HOURS = 48;

    protected $signature = 'aqilas:sync-statuses';

    protected $description = 'Met à jour le statut de remise des SMS AQILAS en attente';

    public function handle(AqilasSmsService $aqilas): int
    {
        $bulkIds = SmsLog::where('status', SmsLog::PENDING)
            ->whereNotNull('bulk_id')
            ->where('sent_at', '>=', now()->subHours(self::WINDOW_HOURS))
            ->distinct()
            ->pluck('bulk_id');

        $updated = 0;
        $failures = 0;

        foreach ($bulkIds as $bulkId) {
            try {
                $statuses = collect($aqilas->getStatus($bulkId))->keyBy('to');
            } catch (AqilasException $e) {
                $failures++;
                $this->warn("$bulkId : {$e->getMessage()}");
                continue;
            }

            foreach (SmsLog::where('bulk_id', $bulkId)->where('status', SmsLog::PENDING)->get() as $log) {
                $row = $statuses->get($log->recipient);
                if ($row === null) {
                    continue;
                }

                $status = SmsLog::statusFromProvider($row['status']);
                $log->update([
                    'provider_status' => $row['status'],
                    'status'          => $status,
                    'delivered_at'    => $status === SmsLog::DELIVERED ? ($row['updated_at'] ?? now()) : $log->delivered_at,
                ]);
                $updated++;
            }
        }

        $this->info("{$bulkIds->count()} envoi(s) vérifié(s), $updated statut(s) mis à jour" . ($failures ? ", $failures en erreur" : '') . '.');

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
