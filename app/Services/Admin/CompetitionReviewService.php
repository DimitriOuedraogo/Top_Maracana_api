<?php

namespace App\Services\Admin;

use App\Models\Competition;
use App\Models\CompetitionReview;
use App\Models\User;
use App\Services\CompetitionReviewNotifier;
use App\Services\Scheduling\CompetitionScheduler;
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
            throw ValidationException::withMessages(['competition' => 'La date de début est arrivée : refusez avec le motif « Autre » pour que l\'organisateur la change.']);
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
            throw ValidationException::withMessages(['message' => 'Précisez le motif du refus.']);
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

    /** Toujours en attente le jour de son début : de nouveau un brouillon, sans compter dans les renvois */
    public function rejectStartDatePassed(Competition $competition): void
    {
        $competition->forceFill([
            'status'                => Competition::DRAFT,
            'reviewed_at'           => now(),
            'rejection_reason'      => Competition::START_DATE_PASSED,
            'rejection_message'     => 'Le Maracana n\'a pas pu être validé avant sa date de début : choisissez une nouvelle date puis renvoyez-le.',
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
