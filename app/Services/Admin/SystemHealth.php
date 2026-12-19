<?php

namespace App\Services\Admin;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\SmsLogs\SmsLogResource;
use App\Filament\Pages\SystemHealth as SystemHealthPage;
use App\Filament\Widgets\SmsStatsOverview;
use App\Models\Competition;
use App\Models\FailedJob;
use App\Models\SmsLog;
use App\Support\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * État de santé de l'application : file d'attente, tâches en échec, planificateur, SMS, modération.
 * Seuils : config/admin.php (health).
 */
class SystemHealth
{
    /** @return array{driver: string, pending: int|null, oldest_at: ?CarbonImmutable, stalled: bool} */
    public function queue(): array
    {
        $driver = (string) config('queue.default');
        if ($driver !== 'database') {
            return ['driver' => $driver, 'pending' => null, 'oldest_at' => null, 'stalled' => false];
        }

        $oldest = DB::table('jobs')->min('created_at');
        $oldestAt = $oldest !== null ? CarbonImmutable::createFromTimestamp((int) $oldest) : null;

        return [
            'driver'    => $driver,
            'pending'   => DB::table('jobs')->count(),
            'oldest_at' => $oldestAt,
            'stalled'   => $oldestAt !== null && $oldestAt->lt(now()->subMinutes((int) config('admin.health.queue_stalled_minutes'))),
        ];
    }

    public function failedJobs(): int
    {
        return FailedJob::count();
    }

    /** @return array{total: int, failed: int, rate: int, alert: bool} */
    public function sms(): array
    {
        $last24h = SmsLog::where('created_at', '>=', now()->subDay());
        $total = (clone $last24h)->count();
        $failed = (clone $last24h)->where('status', SmsLog::FAILED)->count();
        $rate = $total ? (int) round($failed * 100 / $total) : 0;

        return [
            'total'  => $total,
            'failed' => $failed,
            'rate'   => $rate,
            'alert'  => $failed >= (int) config('admin.health.sms_failure_min_count') && $rate > (int) config('admin.health.sms_failure_rate_percent'),
        ];
    }

    /** Tournois publiés, ni vérifiés ni masqués (publiés directement, sans passer par la validation) */
    public static function competitionsToVerify(): Builder
    {
        return Competition::query()
            ->whereNotIn('status', Competition::UNPUBLISHED_STATUSES)
            ->where('is_verified', false)
            ->whereNull('hidden_at');
    }

    /** Maracanas envoyés pour validation, à approuver ou refuser */
    public static function competitionsToReview(): Builder
    {
        return Competition::query()->where('status', Competition::PENDING_REVIEW);
    }

    /**
     * Problèmes à signaler, du plus grave au moins grave.
     *
     * Sans $system (administrateur Maracanas) : seulement les alertes sur les Maracanas.
     *
     * @return list<array{level: string, message: string, url: ?string}> level : danger, warning, info
     */
    public function alerts(bool $system = true): array
    {
        $alerts = $system ? $this->systemAlerts() : [];

        return array_merge($alerts, $this->competitionAlerts());
    }

    /** Serveur, file d'attente, tâches planifiées, SMS : administrateur principal */
    private function systemAlerts(): array
    {
        $alerts = [];
        $healthUrl = SystemHealthPage::getUrl();

        if (\App\Models\User::principalAdminEmail() === null) {
            $alerts[] = ['level' => 'warning', 'url' => null,
                'message' => 'Administrateur principal non désigné (ADMIN_PRINCIPAL_EMAIL dans le .env) : tous les admins ont accès à tout.'];
        }

        $queue = $this->queue();
        if ($queue['stalled']) {
            $alerts[] = ['level' => 'danger', 'url' => $healthUrl,
                'message' => "File d'attente bloquée : {$queue['pending']} tâche(s) en attente depuis " . $queue['oldest_at']->diffForHumans(now(), true) . '. Vérifie que queue:work tourne.'];
        }

        foreach (SchedulerHeartbeat::tasks() as $task) {
            if ($task['status'] === 'late') {
                $alerts[] = ['level' => 'danger', 'url' => $healthUrl,
                    'message' => "{$task['label']} : " . ($task['last_run'] ? 'dernier passage ' . $task['last_run']->diffForHumans() : 'jamais lancé') . '. Vérifie que schedule:work tourne.'];
            }
        }

        if ($failed = $this->failedJobs()) {
            $alerts[] = ['level' => 'warning', 'url' => $healthUrl, 'message' => "$failed tâche(s) en échec."];
        }

        $sms = $this->sms();
        if ($sms['alert']) {
            $alerts[] = ['level' => 'danger', 'url' => SmsLogResource::getUrl(),
                'message' => "SMS : {$sms['failed']} sur {$sms['total']} non remis en 24 h ({$sms['rate']} %)."];
        }

        if (filled(config('services.aqilas.token'))) {
            $credit = SmsStatsOverview::credit();
            if ($credit === null) {
                $alerts[] = ['level' => 'warning', 'url' => SmsLogResource::getUrl(), 'message' => 'Crédit AQILAS illisible (AQILAS injoignable ou token refusé).'];
            } elseif ($credit['credit'] < (float) config('services.aqilas.credit_alert_threshold')) {
                $alerts[] = ['level' => 'danger', 'url' => SmsLogResource::getUrl(),
                    'message' => 'Crédit AQILAS bas : ' . number_format($credit['credit'], 0, ',', ' ') . ' ' . ($credit['currency'] === 'XOF' ? 'FCFA' : $credit['currency']) . '. Recharge le compte.'];
            }
        }

        return $alerts;
    }

    /** Signalements, validation et vérification des Maracanas : tous les admins */
    private function competitionAlerts(): array
    {
        $alerts = [];

        if ($reports = \App\Models\Report::where('status', \App\Models\Report::OPEN)->count()) {
            $alerts[] = ['level' => 'warning', 'url' => \App\Filament\Resources\Reports\ReportResource::getUrl(),
                'message' => "$reports signalement(s) à traiter."];
        }

        $overdue = self::competitionsToReview()->where('submitted_at', '<=', now()->subHours((int) config('competitions.review_hours')))->count();
        if ($overdue) {
            $alerts[] = ['key' => 'review_overdue', 'level' => 'danger', 'url' => CompetitionResource::getUrl('index', ['tab' => 'to_review']),
                'message' => "$overdue Maracana(s) en attente depuis plus de " . (int) config('competitions.review_hours') . ' h : la réponse promise à l\'organisateur est en retard.'];
        }

        if ($toReview = self::competitionsToReview()->count()) {
            $alerts[] = ['key' => 'to_review', 'level' => 'warning', 'url' => CompetitionResource::getUrl('index', ['tab' => 'to_review']),
                'message' => "$toReview Maracana(s) à valider."];
        }

        if ($toVerify = self::competitionsToVerify()->count()) {
            $alerts[] = ['level' => 'info', 'url' => CompetitionResource::getUrl('index', ['tab' => 'to_verify']),
                'message' => "$toVerify tournoi(s) à vérifier."];
        }

        return $alerts;
    }
}
