<?php

namespace App\Filament\Widgets;

use App\Exceptions\Aqilas\AqilasException;
use App\Models\SmsLog;
use App\Services\AqilasSmsService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** SMS du jour et du mois, coût, taux d'échec et crédit AQILAS (mis en cache 10 minutes) */
class SmsStatsOverview extends StatsOverviewWidget
{
    // Crédit et remise des SMS : administrateur principal
    public static function canView(): bool
    {
        return \App\Filament\Support\AdminAccess::isPrincipal();
    }

    protected ?string $pollingInterval = '30s';

    protected static ?int $sort = 2;

    protected ?string $heading = 'SMS';

    public const CREDIT_CACHE_KEY = 'admin.aqilas_credit';

    protected function getStats(): array
    {
        $today = SmsLog::where('created_at', '>=', today());
        $month = SmsLog::where('created_at', '>=', now()->startOfMonth());
        $monthCount = (clone $month)->count();
        $failed = (clone $month)->where('status', SmsLog::FAILED)->count();
        $credit = self::credit();
        $threshold = (float) config('services.aqilas.credit_alert_threshold');

        return [
            Stat::make('SMS aujourd\'hui', (clone $today)->count())
                ->description(self::money((float) (clone $today)->sum('cost'))),
            Stat::make('SMS ce mois-ci', $monthCount)
                ->description(self::money((float) (clone $month)->sum('cost'))),
            Stat::make('Échecs ce mois-ci', $monthCount ? round($failed * 100 / $monthCount) . ' %' : '0 %')
                ->description("$failed SMS non remis")
                ->color($failed > 0 ? 'danger' : 'success'),
            Stat::make('Crédit AQILAS', $credit === null ? 'Indisponible' : self::money($credit['credit'], $credit['currency']))
                ->description($credit === null ? 'Token manquant ou AQILAS injoignable' : ($credit['credit'] < $threshold ? 'Sous le seuil d\'alerte : rechargez' : 'Mis à jour toutes les 10 min'))
                ->color($credit === null || $credit['credit'] < $threshold ? 'danger' : 'success'),
        ];
    }

    /** @return array{credit: float, currency: string}|null */
    public static function credit(): ?array
    {
        $cached = Cache::remember(self::CREDIT_CACHE_KEY, 600, function () {
            try {
                return ['ok' => true] + app(AqilasSmsService::class)->getCredit();
            } catch (AqilasException) {
                return ['ok' => false];
            } catch (\Throwable $e) {
                Log::warning('Crédit AQILAS illisible pour le tableau de bord', ['error' => $e->getMessage()]);
                return ['ok' => false];
            }
        });

        return $cached['ok'] ? ['credit' => $cached['credit'], 'currency' => $cached['currency']] : null;
    }

    private static function money(float $amount, string $currency = 'XOF'): string
    {
        return number_format($amount, 0, ',', ' ') . ' FCFA'; // XOF = FCFA, affiché comme dans l'app
    }
}
