<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Dernier passage de chaque tâche planifiée (routes/console.php), pour détecter un schedule:work arrêté.
 */
final class SchedulerHeartbeat
{
    /** Commande → [libellé, délai maximal attendu entre deux passages (minutes), tâche AQILAS ?] */
    public const TASKS = [
        'matches:send-reminders' => ['Rappels de match', null, false],   // délai : config admin.health.scheduler_late_minutes
        'aqilas:sync-statuses'   => ['Statuts des SMS', 30, true],
        'aqilas:credit'          => ['Crédit AQILAS', 120, true],
    ];

    public static function record(string $command): void
    {
        Cache::forever(self::key($command), now()->toIso8601String());
    }

    public static function lastRun(string $command): ?CarbonImmutable
    {
        $value = Cache::get(self::key($command));

        return $value ? CarbonImmutable::parse($value) : null;
    }

    /**
     * @return list<array{command: string, label: string, last_run: ?CarbonImmutable, status: string}>
     *         status : ok, late (en retard ou jamais lancée), disabled (tâche AQILAS sans token)
     */
    public static function tasks(): array
    {
        $tasks = [];

        foreach (self::TASKS as $command => [$label, $maxMinutes, $needsAqilas]) {
            $lastRun = self::lastRun($command);
            $maxMinutes ??= (int) config('admin.health.scheduler_late_minutes');

            $status = match (true) {
                $needsAqilas && blank(config('services.aqilas.token')) => 'disabled',
                $lastRun === null || $lastRun->lt(now()->subMinutes($maxMinutes)) => 'late',
                default => 'ok',
            };

            $tasks[] = ['command' => $command, 'label' => $label, 'last_run' => $lastRun, 'status' => $status];
        }

        return $tasks;
    }

    private static function key(string $command): string
    {
        return "scheduler:last-run:$command";
    }
}
