<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Competition;
use App\Models\Report;
use App\Models\Team;
use App\Models\User;
use App\Services\Admin\AdminActionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Signalements : envoyés depuis l'app (un par utilisateur et par élément tant qu'il est ouvert),
 * traités ou rejetés depuis le tableau de bord, avec réponse au signaleur.
 */
class ReportService
{
    public function __construct(
        private AdminActionService $audit,
        private NotificationService $notifications,
        private FcmService $fcm
    ) {
    }

    public function reportCompetition(User $reporter, string $competitionId, string $reason, ?string $message): Report
    {
        $competition = Competition::find($competitionId) ?? throw new \Exception('Compétition introuvable.', 404);
        if ($competition->organizer_id === $reporter->id) {
            throw new ApiException('Tu ne peux pas signaler ton propre Maracana.', 422, 'cannot_report_own');
        }

        return $this->create($reporter, $competition, $reason, $message);
    }

    public function reportTeam(User $reporter, string $teamId, string $reason, ?string $message): Report
    {
        $team = Team::find($teamId) ?? throw new \Exception('Équipe introuvable.', 404);
        if ($team->manager_id === $reporter->id) {
            throw new ApiException('Tu ne peux pas signaler ta propre équipe.', 422, 'cannot_report_own');
        }

        return $this->create($reporter, $team, $reason, $message);
    }

    /** Traité (mesure prise) ou rejeté ; le signaleur est prévenu */
    public function handle(User $admin, Report $report, string $status, string $resolution): void
    {
        $this->audit->record($admin, $status === Report::RESOLVED ? 'report_resolved' : 'report_dismissed', $report,
            ['resolution' => $resolution, 'target' => $report->targetLabel()], function () use ($admin, $report, $status, $resolution) {
                $report->update(['status' => $status, 'handled_by' => $admin->id, 'handled_at' => now(), 'resolution' => $resolution]);
            });

        try {
            $reporter = $report->reporter;
            $body = 'Ton signalement (' . $report->targetLabel() . ') a été examiné par l\'équipe Top Maracana. Merci pour ton aide !';
            $notification = $this->notifications->create($reporter->id, 'report_handled', 'Signalement examiné', $body, ['report_id' => $report->id], 'user.' . $reporter->id);
            $this->fcm->send($reporter->fcm_token ?? '', 'Signalement examiné', $body, ['type' => 'report_handled', 'notification_id' => $notification->id, 'report_id' => (string) $report->id]);
        } catch (\Throwable $e) {
            Log::error('Réponse au signalement non envoyée', ['report_id' => $report->id, 'error' => $e->getMessage()]);
        }
    }

    private function create(User $reporter, Model $target, string $reason, ?string $message): Report
    {
        $alreadyOpen = Report::where('reporter_id', $reporter->id)->where('reportable_type', $target->getMorphClass())
            ->where('reportable_id', $target->getKey())->where('status', Report::OPEN)->exists();
        if ($alreadyOpen) {
            throw new ApiException('Tu as déjà signalé cet élément : l\'équipe Top Maracana l\'examine.', 409, 'already_reported');
        }

        return Report::create([
            'reporter_id'     => $reporter->id,
            'reportable_type' => $target->getMorphClass(),
            'reportable_id'   => $target->getKey(),
            'reason'          => $reason,
            'message'         => $message,
            'status'          => Report::OPEN,
        ]);
    }
}
