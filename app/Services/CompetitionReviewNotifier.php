<?php

namespace App\Services;

use App\Models\Competition;
use Illuminate\Support\Facades\Log;

/**
 * Notifications à l'organisateur sur la validation de son Maracana (in-app + push, gratuites).
 * Les données sont des chaînes (exigence FCM). Une erreur d'envoi n'annule jamais la décision.
 */
class CompetitionReviewNotifier
{
    public function __construct(
        private NotificationService $notifications,
        private FcmService $fcm
    ) {
    }

    public function approved(Competition $competition): void
    {
        $this->send($competition, 'competition_approved', 'Maracana validé',
            "Ton Maracana {$competition->name} est validé : les inscriptions sont ouvertes.");
    }

    public function rejected(Competition $competition): void
    {
        $label = Competition::rejectionLabel($competition->rejection_reason);
        $left = $competition->resubmitsLeft();
        $body = "Ton Maracana {$competition->name} n'a pas été validé : $label."
            . ($competition->rejection_message ? " {$competition->rejection_message}" : '')
            . ' Corrige-le puis renvoie-le' . ($left === null ? '.' : " ($left renvoi" . ($left > 1 ? 's' : '') . ' restant' . ($left > 1 ? 's' : '') . ').');

        $this->send($competition, 'competition_rejected', 'Maracana à corriger', $body, array_filter([
            'reason'         => $competition->rejection_reason,
            'message'        => $competition->rejection_message ?? $label,
            'resubmits_left' => $left === null ? null : (string) $left,
            'step'           => $competition->rejection_step === null ? null : (string) $competition->rejection_step,
        ], fn ($value) => $value !== null));
    }

    public function failed(Competition $competition): void
    {
        $message = "Ton Maracana {$competition->name} a été refusé " . ((int) config('competitions.max_resubmits') + 1)
            . ' fois : il ne peut plus être envoyé. Crée un nouveau Maracana.';

        $this->send($competition, 'competition_failed', 'Maracana refusé définitivement', $message, ['message' => $message]);
    }

    /** Le Maracana n'existe plus : la notification garde son nom et le motif (l'app ne doit pas ouvrir la fiche) */
    public function deleted(Competition $competition, string $reason, ?string $message): void
    {
        $label = Competition::DELETION_REASONS[$reason] ?? $reason;
        $body = "Ton Maracana {$competition->name} a été supprimé par l'équipe Top Maracana : $label."
            . ($message ? " $message" : '');

        $this->send($competition, 'competition_deleted', 'Maracana supprimé', $body, array_filter([
            'competition_name' => $competition->name,
            'reason'           => $reason,
            'message'          => $message ?? $label,
        ], fn ($value) => $value !== null));
    }

    public function draftExpiring(Competition $competition): void
    {
        $expiresAt = $competition->draftExpiresAt();

        $this->send($competition, 'draft_expiring', 'Brouillon bientôt supprimé',
            "Ton brouillon {$competition->name} sera supprimé le {$expiresAt->format('d/m')} si tu ne le modifies pas.",
            ['expires_at' => $expiresAt->toIso8601String()]);
    }

    private function send(Competition $competition, string $type, string $title, string $body, array $data = []): void
    {
        try {
            $organizer = $competition->organizer;
            $data = ['competition_id' => (string) $competition->id] + $data;
            $notification = $this->notifications->create($organizer->id, $type, $title, $body, $data, 'organizer.' . $organizer->id);
            $this->fcm->send($organizer->fcm_token ?? '', $title, $body, ['type' => $type, 'notification_id' => (string) $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de validation non envoyée', ['competition_id' => $competition->id, 'type' => $type, 'error' => $e->getMessage()]);
        }
    }
}
