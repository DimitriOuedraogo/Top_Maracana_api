<?php

namespace App\Services\Admin;

use App\Models\Competition;
use App\Models\CompetitionReview;
use App\Models\User;
use App\Services\CompetitionReviewNotifier;
use App\Services\Scheduling\CompetitionScheduler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Décisions sur les Maracanas envoyés pour validation. Chaque décision est tracée
 * (journal admin + historique competition_reviews) et l'organisateur est prévenu.
 */
class CompetitionReviewService
{
    public function __construct(
        private AdminActionService $actions,
        private CompetitionReviewNotifier $notifier,
        private CompetitionScheduler $scheduler
    ) {
    }

    /** Inscriptions ouvertes ; approuvé vaut vérifié (badge dans l'app) */
    public function approve(User $admin, Competition $competition): void
    {
        $this->ensurePending($competition);

        if ($competition->start_date->lte(now()->startOfDay())) {
            throw ValidationException::withMessages(['competition' => 'La date de début est arrivée : refuse avec le motif « Autre » pour que l\'organisateur la change.']);
        }

        $this->actions->record($admin, 'competition_approved', $competition, [], function () use ($admin, $competition) {
            $competition->forceFill([
                'status'            => 'registration_open',
                'reviewed_at'       => now(),
                'is_verified'       => true,
                'rejection_reason'  => null,
                'rejection_message' => null,
                'rejection_step'    => null,
                'rejected_at'       => null,
            ])->save();
            $this->scheduler->refreshEndDate($competition);
            CompetitionReview::create(['competition_id' => $competition->id, 'admin_id' => $admin->id, 'decision' => CompetitionReview::APPROVED]);
        });

        $this->notifier->approved($competition);
    }

    /**
     * Refus avec motif : de nouveau un brouillon à corriger. Au-delà de max_resubmits renvois refusés,
     * le Maracana est échoué (définitif).
     */
    public function reject(User $admin, Competition $competition, string $reason, ?string $message = null, ?int $step = null): void
    {
        $this->ensurePending($competition);

        if (!array_key_exists($reason, Competition::REJECTION_REASONS)) {
            throw ValidationException::withMessages(['reason' => 'Motif de refus inconnu.']);
        }
        $message = trim((string) $message) ?: null;
        if ($reason === 'other' && $message === null) {
            throw ValidationException::withMessages(['message' => 'Précise le motif du refus.']);
        }

        $rejections = $competition->rejections_count + 1;
        $failed = $rejections > (int) config('competitions.max_resubmits');
        $details = array_filter(['reason' => $reason, 'message' => $message, 'step' => $step, 'rejection' => $rejections]);

        $this->actions->record($admin, $failed ? 'competition_failed' : 'competition_rejected', $competition, $details,
            function () use ($admin, $competition, $reason, $message, $step, $rejections, $failed) {
                $competition->forceFill([
                    'status'                => $failed ? Competition::FAILED : Competition::DRAFT,
                    'reviewed_at'           => now(),
                    'rejections_count'      => $rejections,
                    'rejection_reason'      => $reason,
                    'rejection_message'     => $message,
                    'rejection_step'        => $step,
                    'rejected_at'           => now(),
                    'failed_at'             => $failed ? now() : null,
                    'draft_touched_at'      => now(),
                    'draft_warning_sent_at' => null,
                ])->save();
                CompetitionReview::create([
                    'competition_id' => $competition->id, 'admin_id' => $admin->id,
                    'decision' => $failed ? CompetitionReview::FAILED : CompetitionReview::REJECTED,
                    'reason' => $reason, 'message' => $message, 'step' => $step,
                ]);
            });

        $failed ? $this->notifier->failed($competition) : $this->notifier->rejected($competition);
    }

    /**
     * Suppression définitive d'un brouillon ou d'un Maracana en attente, avec un motif envoyé à l'organisateur.
     * Un Maracana publié ne se supprime pas (il se suspend ou se masque).
     */
    public function delete(User $admin, Competition $competition, string $reason, ?string $message = null): void
    {
        if (!array_key_exists($reason, Competition::DELETION_REASONS)) {
            throw ValidationException::withMessages(['reason' => 'Motif de suppression inconnu.']);
        }
        $message = trim((string) $message) ?: null;
        if ($reason === 'other' && $message === null) {
            throw ValidationException::withMessages(['message' => 'Précise le motif de la suppression.']);
        }

        $competition->loadMissing('organizer');
        $poster = null;

        DB::transaction(function () use ($admin, $competition, $reason, $message, &$poster) {
            $current = Competition::lockForUpdate()->find($competition->id);
            if ($current === null) {
                throw ValidationException::withMessages(['competition' => 'Ce Maracana a déjà été supprimé.']);
            }
            if (!in_array($current->status, [Competition::DRAFT, Competition::PENDING_REVIEW], true)) {
                throw ValidationException::withMessages(['competition' => 'Seul un brouillon ou un Maracana en attente de validation peut être supprimé.']);
            }

            $poster = $current->poster_image;
            $details = array_filter(['reason' => $reason, 'message' => $message, 'status' => $current->status,
                'organizer' => $competition->organizer?->name]);

            $this->actions->record($admin, 'competition_deleted', $current, $details, fn () => $current->delete());
        });

        if ($poster) {
            Storage::disk('public')->delete($poster);
        }

        $this->notifier->deleted($competition, $reason, $message);
    }

    /** Toujours en attente le jour de son début : de nouveau un brouillon, sans compter dans les renvois */
    public function rejectStartDatePassed(Competition $competition): void
    {
        $competition->forceFill([
            'status'                => Competition::DRAFT,
            'reviewed_at'           => now(),
            'rejection_reason'      => Competition::START_DATE_PASSED,
            'rejection_message'     => 'Le Maracana n\'a pas pu être validé avant sa date de début : choisis une nouvelle date puis renvoie-le.',
            'rejection_step'        => 1,
            'rejected_at'           => now(),
            'draft_touched_at'      => now(),
            'draft_warning_sent_at' => null,
        ])->save();

        CompetitionReview::create([
            'competition_id' => $competition->id, 'decision' => CompetitionReview::REJECTED,
            'reason' => Competition::START_DATE_PASSED, 'message' => $competition->rejection_message, 'step' => 1,
        ]);

        $this->notifier->rejected($competition);
    }

    private function ensurePending(Competition $competition): void
    {
        if ($competition->status !== Competition::PENDING_REVIEW) {
            throw ValidationException::withMessages(['competition' => 'Ce Maracana n\'est plus en attente de validation.']);
        }
    }
}
