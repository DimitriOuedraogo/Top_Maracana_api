<?php

namespace App\Console\Commands;

use App\Exceptions\Aqilas\AqilasException;
use App\Models\User;
use App\Services\AqilasSmsService;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Solde AQILAS, avec alerte (journal + notification aux admins, une fois par jour) sous le seuil configuré.
 * Planifiée toutes les heures quand le token est configuré (routes/console.php).
 */
class AqilasCredit extends Command
{
    protected $signature = 'aqilas:credit';

    protected $description = 'Affiche le crédit SMS restant chez AQILAS et alerte sous le seuil configuré';

    public function handle(AqilasSmsService $aqilas, NotificationService $notifications): int
    {
        try {
            ['credit' => $credit, 'currency' => $currency] = $aqilas->getCredit();
        } catch (AqilasException $e) {
            $this->error($e->getMessage());
            Log::error('Crédit AQILAS illisible', ['error' => $e->getMessage()]);
            return self::FAILURE;
        }

        $threshold = (float) config('services.aqilas.credit_alert_threshold');
        $this->info('Crédit AQILAS : ' . number_format($credit, 0, ',', ' ') . " $currency");

        if ($credit < $threshold) {
            $message = 'Crédit SMS AQILAS bas : ' . number_format($credit, 0, ',', ' ') . " $currency (seuil " . number_format($threshold, 0, ',', ' ') . " $currency). Rechargez le compte.";
            $this->warn($message);

            if (Cache::add('aqilas-credit-alert:' . now()->toDateString(), true, now()->endOfDay())) {
                Log::critical($message, ['credit' => $credit, 'threshold' => $threshold]);

                foreach (User::where('role', 'admin')->get() as $admin) {
                    $notifications->create($admin->id, 'sms_credit_low', 'Crédit SMS bas', $message, ['credit' => $credit, 'currency' => $currency], 'user.' . $admin->id);
                }
            }
        }

        return self::SUCCESS;
    }
}
