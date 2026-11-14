<?php

namespace App\Jobs;

use App\Models\GameMatch;
use App\Models\Team;
use App\Services\FcmService;
use App\Services\NotificationService;
use App\Notifications\ResultatMatch;
use App\Support\MatchPresenter;
use App\Support\SmsNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Notifie les deux capitaines d'un match (notification + push + temps réel) :
 * - match_result : résultat à la clôture (ou après les tirs au but en phase finale) ;
 * - result_corrected : résultat corrigé après la fin du match.
 * Envoyée en file d'attente après le commit : ne peut pas faire échouer l'action de l'organisateur.
 */
class NotifyMatchCaptains implements ShouldQueue
{
    use Queueable;

    public const MATCH_RESULT = 'match_result';
    public const RESULT_CORRECTED = 'result_corrected';

    public function __construct(
        public string $matchId,
        public string $kind
    ) {
    }

    public function handle(NotificationService $notifications, FcmService $fcm): void
    {
        $match = GameMatch::with(['competition', 'homeTeam.manager', 'awayTeam.manager', 'goals', 'result'])->find($this->matchId);

        if (!$match) {
            return;
        }

        $score = MatchPresenter::score($match);
        $penalties = MatchPresenter::penalties($match);
        $line = "{$match->homeTeam->name} {$score['home']} – {$score['away']} {$match->awayTeam->name}";

        if ($this->kind === self::MATCH_RESULT) {
            SmsNotifications::toTeams('result', [$match->homeTeam, $match->awayTeam], fn () => new ResultatMatch($match));
        }

        foreach ([
            [$match->homeTeam, $match->awayTeam, $score['home'], $score['away'], $penalties['home'] ?? null, $penalties['away'] ?? null],
            [$match->awayTeam, $match->homeTeam, $score['away'], $score['home'], $penalties['away'] ?? null, $penalties['home'] ?? null],
        ] as [$team, $opponent, $for, $against, $penFor, $penAgainst]) {
            [$title, $body] = $this->kind === self::RESULT_CORRECTED
                ? ['Résultat corrigé', "Résultat corrigé : $line"]
                : [$match->competition->name, $this->outcome($opponent, $for, $against, $penFor, $penAgainst)];

            $this->send($notifications, $fcm, $team, $title, $body, [
                'competition_id' => $match->competition_id,
                'match_id'       => $match->id,
                'team_id'        => $team->id,
            ]);
        }
    }

    /** « Victoire 2 – 1 contre X. », « Match nul 1 – 1 contre X, victoire aux tirs au but (4 – 3). » */
    private function outcome(Team $opponent, int $for, int $against, ?int $penFor, ?int $penAgainst): string
    {
        if ($for !== $against) {
            return ($for > $against ? 'Victoire' : 'Défaite') . " $for – $against contre {$opponent->name}.";
        }

        $text = "Match nul $for – $against contre {$opponent->name}";
        if ($penFor !== null && $penFor !== $penAgainst) {
            $text .= ', ' . ($penFor > $penAgainst ? 'victoire' : 'défaite') . " aux tirs au but ($penFor – $penAgainst)";
        }

        return $text . '.';
    }

    /** Un capitaine en erreur est journalisé sans bloquer l'autre. */
    private function send(NotificationService $notifications, FcmService $fcm, Team $team, string $title, string $body, array $data): void
    {
        try {
            $manager = $team->manager;
            $notification = $notifications->create($manager->id, $this->kind, $title, $body, $data, 'team.' . $team->id);

            $fcm->send($manager->fcm_token ?? '', $title, $body,
                ['type' => $this->kind, 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de match non envoyée', [
                'match_id' => $this->matchId, 'team_id' => $team->id, 'kind' => $this->kind, 'error' => $e->getMessage(),
            ]);
        }
    }
}
