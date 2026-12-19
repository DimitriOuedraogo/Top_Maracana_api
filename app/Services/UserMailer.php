<?php

namespace App\Services;

use App\Mail\SimpleMail;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * E-mails aux utilisateurs (organisateurs surtout), seulement à une adresse vérifiée.
 * Ils doublent la notification de l'app pour ce qui touche à la validation des Maracanas et aux décisions
 * de l'équipe Top Maracana ; inscriptions, rappels et résultats restent en notification seulement.
 * Envoi par la file d'attente : une erreur d'envoi n'annule jamais l'action.
 */
class UserMailer
{
    /** Notifications qui partent aussi par e-mail */
    public const EMAIL_TYPES = [
        'competition_approved', 'competition_rejected', 'competition_failed', 'competition_deleted', 'draft_expiring',
        'competition_moderated', 'competition_suspended', 'competition_resumed', 'admin_message',
        'match_postponed', 'match_rescheduled', 'match_forfeit', 'match_cancelled',
        'account_warning',
    ];

    public const FOOTER = 'Tu reçois cet e-mail car ton adresse est enregistrée dans ton profil Top Maracana. '
        . 'Pour ne plus en recevoir, retire-la dans Mon profil.';

    // ── Code et changement d'adresse ──────────────────────────

    public function code(User $user, string $email, string $code, int $minutes): void
    {
        $this->send($email, [
            'subject' => "Ton code Top Maracana : $code",
            'title'   => 'Vérifie ton e-mail',
            'name'    => SimpleMail::firstName($user->name),
            'lines'   => ['Voici ton code pour vérifier ton e-mail :'],
            'code'    => $code,
            'footer'  => "Ce code marche pendant $minutes minutes. Si ce n'est pas toi, ignore cet e-mail.",
        ]);
    }

    /** Prévient l'ancienne adresse quand une nouvelle est vérifiée (sécurité) */
    public function emailChanged(User $user, string $oldEmail, string $newEmail): void
    {
        $this->send($oldEmail, [
            'subject' => 'Ton e-mail Top Maracana a été changé',
            'title'   => 'Ton e-mail a été changé',
            'name'    => SimpleMail::firstName($user->name),
            'lines'   => ["Ton compte Top Maracana utilise maintenant l'adresse $newEmail.",
                'Tu ne recevras plus nos e-mails ici. Si ce n\'est pas toi, contacte-nous.'],
            'footer'  => 'Tu reçois cet e-mail car cette adresse était enregistrée sur ton compte Top Maracana.',
        ]);
    }

    // ── Validation des Maracanas ──────────────────────────────

    /** « Demande bien reçue » à chaque envoi pour validation (premier envoi, renvoi après refus ou après retrait) */
    public function submissionReceived(Competition $competition): void
    {
        $user = $competition->organizer;
        if (!$user || !($email = $user->verifiedEmail())) {
            return;
        }

        $dueAt = $competition->reviewDueAt();
        $left = $competition->resubmitsLeft();
        $refused = $competition->rejections_count > 0;

        $this->send($email, [
            'subject' => "Ton Maracana « {$competition->name} » est bien reçu",
            'title'   => $refused ? 'Ton Maracana corrigé est bien reçu' : 'Ton Maracana est bien reçu',
            'name'    => SimpleMail::firstName($user->name),
            'lines'   => [
                "L'équipe Top Maracana va vérifier ton Maracana « {$competition->name} ».",
                'Tu recevras un e-mail dès qu\'il sera validé ou s\'il faut corriger quelque chose.',
                'Pendant l\'attente, tu ne peux pas le modifier. Tu peux retirer ta demande depuis l\'app.',
            ],
            'details' => array_filter([
                'Envoyé le'          => $competition->submitted_at?->format('d/m') . ' à ' . $competition->submitted_at?->format('H:i'),
                'Réponse au plus tard' => $dueAt ? $dueAt->format('d/m') . ' à ' . $dueAt->format('H:i') : null,
                'Renvois restants'   => $refused && $left !== null ? (string) $left : null,
            ]),
            'footer'  => self::FOOTER,
        ]);
    }

    // ── Notifications doublées par e-mail ─────────────────────

    public function notification(AppNotification $notification): void
    {
        if (!in_array($notification->type, self::EMAIL_TYPES, true)) {
            return;
        }

        $user = User::find($notification->user_id);
        if (!$user || $user->isAdmin() || !($email = $user->verifiedEmail())) {
            return;
        }

        $this->send($email, ['name' => SimpleMail::firstName($user->name), 'footer' => self::FOOTER] + $this->letterFor($notification));
    }

    /** Contenu de l'e-mail : écrit pour les décisions de validation, repris de la notification pour le reste */
    private function letterFor(AppNotification $notification): array
    {
        $data = $notification->data ?? [];
        $competition = isset($data['competition_id']) ? Competition::find($data['competition_id']) : null;
        $name = $data['competition_name'] ?? $competition?->name;

        return match ($notification->type) {
            'competition_approved' => [
                'subject' => "Ton Maracana « $name » est validé",
                'title'   => 'Ton Maracana est validé',
                'lines'   => ["Bonne nouvelle : ton Maracana « $name » est validé. Les inscriptions sont ouvertes.",
                    'Ouvre l\'app Top Maracana pour suivre les inscriptions.'],
                'details' => array_filter(['Début' => $competition?->start_date?->format('d/m/Y'), 'Équipes' => $competition ? (string) $competition->max_teams : null]),
            ],
            'competition_rejected' => [
                'subject' => "Ton Maracana « $name » est à corriger",
                'title'   => 'Ton Maracana est à corriger',
                'lines'   => ($competition?->rejection_reason === Competition::START_DATE_PASSED
                    ? ["Ton Maracana « $name » n'a pas pu être validé avant sa date de début.", 'Choisis une nouvelle date dans l\'app Top Maracana, puis renvoie-le.']
                    : ["Ton Maracana « $name » n'a pas été validé.", 'Corrige-le dans l\'app Top Maracana, puis renvoie-le.']),
                'details' => array_filter([
                    'Motif'                => Competition::rejectionLabel($competition?->rejection_reason ?? ($data['reason'] ?? null)),
                    'Message de l\'équipe' => $competition?->rejection_message,
                    'Renvois restants'     => $data['resubmits_left'] ?? null,
                ]),
            ],
            'competition_failed' => [
                'subject' => "Ton Maracana « $name » est refusé",
                'title'   => 'Ton Maracana est refusé',
                'tone'    => 'danger',
                'lines'   => ["Ton Maracana « $name » a été refusé trop de fois : il ne peut plus être envoyé.",
                    'Tu peux créer un nouveau Maracana dans l\'app Top Maracana.'],
            ],
            'competition_deleted' => [
                'subject' => "Ton Maracana « $name » a été supprimé",
                'title'   => 'Ton Maracana a été supprimé',
                'tone'    => 'danger',
                'lines'   => ["L'équipe Top Maracana a supprimé ton Maracana « $name »."],
                'details' => array_filter([
                    'Motif'                => Competition::DELETION_REASONS[$data['reason'] ?? ''] ?? null,
                    'Message de l\'équipe' => ($data['message'] ?? null) !== (Competition::DELETION_REASONS[$data['reason'] ?? ''] ?? null) ? ($data['message'] ?? null) : null,
                ]),
            ],
            'draft_expiring' => [
                'subject' => "Ton brouillon « $name » sera bientôt supprimé",
                'title'   => 'Ton brouillon sera bientôt supprimé',
                'lines'   => [$notification->body, 'Ouvre-le dans l\'app Top Maracana pour le garder.'],
            ],
            default => [
                'subject' => $notification->title . ($name ? " : $name" : ''),
                'title'   => $notification->title,
                'tone'    => in_array($notification->type, ['competition_suspended', 'match_cancelled', 'account_warning'], true) ? 'danger' : 'default',
                'lines'   => [$notification->body, 'Ouvre l\'app Top Maracana pour voir le détail.'],
            ],
        };
    }

    private function send(string $email, array $letter): void
    {
        try {
            Mail::to($email)->queue(new SimpleMail($letter));
        } catch (\Throwable $e) {
            Log::error('E-mail utilisateur non envoyé', ['subject' => $letter['subject'] ?? null, 'error' => $e->getMessage()]);
        }
    }
}
