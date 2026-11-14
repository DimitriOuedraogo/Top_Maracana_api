<?php

namespace App\Jobs;

use App\Models\GameMatch;
use App\Models\Team;
use App\Services\FcmService;
use App\Services\NotificationService;
use App\Notifications\RappelVeilleMatch;
use App\Support\FrenchDate;
use App\Support\SmsNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Rappel d'un match aux managers des deux équipes : la veille, puis 2 h avant le coup d'envoi.
 * Déclenché par la commande matches:send-reminders.
 */
class NotifyMatchReminder implements ShouldQueue
{
    use Queueable;

    public const DAY_BEFORE = 'day_before';
    public const SOON = 'soon';

    private const TITLES = [
        self::DAY_BEFORE => 'Match demain',
        self::SOON       => 'Ton match approche',
    ];

    public function __construct(
        public string $matchId,
        public string $kind
    ) {
    }

    public function handle(NotificationService $notifications, FcmService $fcm): void
    {
        $match = GameMatch::with(['homeTeam.manager', 'awayTeam.manager'])->find($this->matchId);

        // Le match a pu commencer pendant l'attente dans la file
        if (!$match || $match->status !== 'scheduled' || $match->kickoff()->isPast()) {
            return;
        }

        $title = self::TITLES[$this->kind];
        $body = "{$match->homeTeam->name} contre {$match->awayTeam->name}, "
            . FrenchDate::day($match->match_date) . ' à ' . FrenchDate::time($match->match_time) . '.';

        // SMS (payant, désactivé par défaut) seulement pour le rappel de la veille
        if ($this->kind === self::DAY_BEFORE) {
            SmsNotifications::toTeams('reminder', [$match->homeTeam, $match->awayTeam], fn () => new RappelVeilleMatch($match));
        }

        // Un manager des deux équipes ne reçoit qu'un rappel
        foreach (collect([$match->homeTeam, $match->awayTeam])->unique('manager_id') as $team) {
            $this->send($notifications, $fcm, $team, $title, $body, [
                'competition_id' => $match->competition_id,
                'match_id'       => $match->id,
            ]);
        }
    }

    /** Un destinataire en erreur est journalisé sans bloquer l'autre. */
    private function send(NotificationService $notifications, FcmService $fcm, Team $team, string $title, string $body, array $data): void
    {
        try {
            $notification = $notifications->create($team->manager_id, 'match_reminder', $title, $body, $data, 'team.' . $team->id);

            $fcm->send($team->manager->fcm_token ?? '', $title, $body,
                ['type' => 'match_reminder', 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Rappel de match non envoyé', [
                'match_id' => $this->matchId, 'team_id' => $team->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
