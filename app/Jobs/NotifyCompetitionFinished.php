<?php

namespace App\Jobs;

use App\Models\Competition;
use App\Models\Registration;
use App\Models\User;
use App\Services\FcmService;
use App\Services\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Notifications « tournoi terminé » : l'organisateur, le capitaine vainqueur et les autres capitaines.
 * Envoyée en file d'attente après le commit qui a désigné le vainqueur.
 */
class NotifyCompetitionFinished implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $competitionId
    ) {
    }

    public function handle(NotificationService $notifications, FcmService $fcm): void
    {
        $competition = Competition::with(['organizer', 'winner'])->find($this->competitionId);

        if (!$competition || $competition->status !== 'finished' || !$competition->winner) {
            return;
        }

        $finished = "{$competition->name} est terminé";
        $winner = $competition->winner->name;

        // ── Organisateur ──
        $this->send($notifications, $fcm, $competition->organizer, $finished, "Vainqueur : $winner. Tu peux vérifier le palmarès.",
            ['competition_id' => $competition->id], 'organizer.' . $competition->organizer_id);

        // ── Capitaines ──
        $registrations = Registration::with('team.manager')
            ->where('competition_id', $competition->id)
            ->where('status', 'approved')
            ->get();

        foreach ($registrations as $registration) {
            $team = $registration->team;

            [$title, $body] = $team->id === $competition->winner_id
                ? ['Champion ! 🏆', "{$team->name} remporte {$competition->name}. Félicitations !"]
                : [$finished, "Vainqueur : $winner. Merci d'avoir participé !"];

            $this->send($notifications, $fcm, $team->manager, $title, $body,
                ['competition_id' => $competition->id, 'team_id' => $team->id], 'team.' . $team->id);
        }
    }

    /** Un destinataire en erreur est journalisé sans bloquer les autres. */
    private function send(NotificationService $notifications, FcmService $fcm, User $user, string $title, string $body, array $data, string $channel): void
    {
        try {
            $notification = $notifications->create($user->id, 'competition_finished', $title, $body, $data, $channel);

            $fcm->send($user->fcm_token ?? '', $title, $body,
                ['type' => 'competition_finished', 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de fin de tournoi non envoyée', [
                'competition_id' => $this->competitionId, 'user_id' => $user->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
