<?php

namespace App\Jobs;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use App\Services\NotificationService;
use App\Services\Scheduling\CompetitionFormat;
use App\Support\FrenchDate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Notifications « phase finale lancée » : l'organisateur, les capitaines qualifiés et les éliminés.
 * Envoyée en file d'attente après le commit qui a créé le premier tour de phase finale.
 */
class NotifyKnockoutStarted implements ShouldQueue
{
    use Queueable;

    /** Tour → [nom dans le message d'un capitaine, annonce à l'organisateur] */
    private const ROUNDS = [
        'round_of_16' => ['Huitième de finale', 'les huitièmes de finale sont programmés'],
        'quarter'     => ['Quart de finale', 'les quarts de finale sont programmés'],
        'semi'        => ['Demi-finale', 'les demi-finales sont programmées'],
    ];

    public function __construct(
        public string $competitionId
    ) {
    }

    public function handle(NotificationService $notifications, FcmService $fcm): void
    {
        $competition = Competition::with('organizer')->find($this->competitionId);
        $round = $competition ? CompetitionFormat::firstKnockoutRound($competition->groups()->count()) : null;

        if (!$round) {
            return;
        }

        $matches = GameMatch::with(['homeTeam.manager', 'awayTeam.manager'])
            ->where('competition_id', $competition->id)
            ->where('round_type', $round)
            ->orderBy('match_date')
            ->orderBy('match_time')
            ->get();

        if ($matches->isEmpty()) {
            return;
        }

        [$roundName, $announcement] = self::ROUNDS[$round];

        // ── Organisateur ──
        $this->send($notifications, $fcm, $competition->organizer, 'Phase finale lancée', "{$competition->name} : $announcement.",
            ['competition_id' => $competition->id], 'organizer.' . $competition->organizer_id);

        // ── Capitaines qualifiés ──
        foreach ($matches as $match) {
            $when = FrenchDate::day($match->match_date) . ' à ' . FrenchDate::time($match->match_time);

            foreach ([[$match->homeTeam, $match->awayTeam], [$match->awayTeam, $match->homeTeam]] as [$team, $opponent]) {
                $this->sendToCaptain($notifications, $fcm, $competition, $team, 'Bravo, tu es qualifié !', "$roundName contre {$opponent->name}, $when.");
            }
        }

        // ── Capitaines éliminés ──
        $eliminated = Registration::with('team.manager')
            ->where('competition_id', $competition->id)
            ->where('status', 'approved')
            ->whereNotIn('team_id', $matches->pluck('home_team_id')->merge($matches->pluck('away_team_id')))
            ->get();

        foreach ($eliminated as $registration) {
            $this->sendToCaptain($notifications, $fcm, $competition, $registration->team, 'Fin du parcours',
                "{$registration->team->name} s'arrête en phase de groupes. Merci d'avoir participé à {$competition->name} !");
        }
    }

    private function sendToCaptain(NotificationService $notifications, FcmService $fcm, Competition $competition, Team $team, string $title, string $body): void
    {
        $this->send($notifications, $fcm, $team->manager, $title, $body,
            ['competition_id' => $competition->id, 'team_id' => $team->id], 'team.' . $team->id);
    }

    /** Un destinataire en erreur est journalisé sans bloquer les autres. */
    private function send(NotificationService $notifications, FcmService $fcm, User $user, string $title, string $body, array $data, string $channel): void
    {
        try {
            $notification = $notifications->create($user->id, 'knockout_started', $title, $body, $data, $channel);

            $fcm->send($user->fcm_token ?? '', $title, $body,
                ['type' => 'knockout_started', 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de phase finale non envoyée', [
                'competition_id' => $this->competitionId, 'user_id' => $user->id, 'error' => $e->getMessage(),
            ]);
        }
    }
}
