<?php

namespace App\Support;

use App\Models\Team;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Notifications SMS aux managers (payantes) : chacune s'active dans config/sms.php (SMS_NOTIFY_*).
 */
final class SmsNotifications
{
    public static function enabled(string $kind): bool
    {
        return (bool) config("sms.notifications.$kind", false);
    }

    /**
     * Un SMS par manager : un manager des deux équipes n'en reçoit qu'un.
     *
     * @param iterable<Team> $teams
     * @param callable(Team): Notification $notification
     */
    public static function toTeams(string $kind, iterable $teams, callable $notification): void
    {
        if (!self::enabled($kind)) {
            return;
        }

        foreach (collect($teams)->filter()->unique('manager_id') as $team) {
            try {
                $team->notify($notification($team));
            } catch (\Throwable $e) {
                Log::error('Notification SMS non programmée', ['kind' => $kind, 'team_id' => $team->id, 'error' => $e->getMessage()]);
            }
        }
    }
}
