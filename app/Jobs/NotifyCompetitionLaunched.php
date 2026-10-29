<?php

namespace App\Jobs;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Registration;
use App\Models\User;
use App\Services\FcmService;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Notifications « tournoi lancé » : chaque manager d'équipe approuvée et l'organisateur.
 * Envoyée en file d'attente après le commit de l'approbation qui a lancé la compétition :
 * elle ne part pas si la planification a échoué, et ne peut pas faire échouer l'approbation.
 */
class NotifyCompetitionLaunched implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $competitionId
    ) {
    }

    public function handle(NotificationService $notifications, FcmService $fcm): void
    {
        $competition = Competition::with('organizer')->find($this->competitionId);

        if (!$competition || $competition->status !== 'ongoing') {
            return;
        }

        $registrations = Registration::with('team.manager')
            ->where('competition_id', $competition->id)
            ->where('status', 'approved')
            ->get();

        $matches = GameMatch::with(['homeTeam', 'awayTeam'])
            ->where('competition_id', $competition->id)
            ->where('round_type', 'group')
            ->orderBy('match_date')
            ->orderBy('match_time')
            ->get();

        // ── Managers des équipes approuvées ──
        foreach ($registrations as $registration) {
            $team = $registration->team;
            $first = $matches->first(fn (GameMatch $m) => in_array($team->id, [$m->home_team_id, $m->away_team_id], true));

            $body = "Le calendrier de {$competition->name} est prêt. ";
            $body .= $first
                ? 'Ton premier match : ' . self::day($first->match_date) . ' à ' . self::time($first->match_time)
                    . ' contre ' . ($first->home_team_id === $team->id ? $first->awayTeam->name : $first->homeTeam->name) . '.'
                : 'Consulte ton programme.';

            $this->send($notifications, $fcm, $team->manager, "C'est parti !", $body,
                ['competition_id' => $competition->id, 'team_id' => $team->id], 'team.' . $team->id);
        }

        // ── Organisateur ──
        $body = "{$registrations->count()} équipes, {$matches->count()} matchs de poule programmés";
        $body .= $matches->isNotEmpty() ? ' à partir du ' . self::day($matches->first()->match_date) . '.' : '.';
        if ($competition->end_date) {
            $body .= ' Fin prévue le ' . self::day($competition->end_date) . '.';
        }

        $this->send($notifications, $fcm, $competition->organizer, "{$competition->name} a démarré", $body,
            ['competition_id' => $competition->id], 'organizer.' . $competition->organizer_id);
    }

    /** Un destinataire en erreur est journalisé sans bloquer les autres. */
    private function send(NotificationService $notifications, FcmService $fcm, User $user, string $title, string $body, array $data, string $channel): void
    {
        try {
            $notification = $notifications->create($user->id, 'competition_launched', $title, $body, $data, $channel);

            $fcm->send($user->fcm_token ?? '', $title, $body,
                ['type' => 'competition_launched', 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de lancement non envoyée', [
                'competition_id' => $this->competitionId, 'user_id' => $user->id, 'error' => $e->getMessage(),
            ]);
        }
    }

    /** « samedi 7 novembre », « dimanche 1er novembre » */
    private static function day($date): string
    {
        $date = CarbonImmutable::parse($date)->locale('fr');

        return $date->isoFormat('dddd') . ' ' . ($date->day === 1 ? '1er' : $date->day) . ' ' . $date->isoFormat('MMMM');
    }

    /** « 16h00 » */
    private static function time(string $time): string
    {
        return str_replace(':', 'h', substr($time, 0, 5));
    }
}
