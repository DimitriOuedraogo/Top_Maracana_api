<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Services\Admin\CompetitionReviewService;
use App\Services\CompetitionReviewNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Validation des Maracanas (seulement si COMPETITION_REVIEW_REQUIRED) :
 * - en attente le jour de leur début : refus automatique (non compté dans les renvois) ;
 * - brouillons sans activité : prévenus quelques jours avant, puis supprimés.
 */
class CompetitionReviewMaintenance extends Command
{
    protected $signature = 'competitions:review-maintenance';

    protected $description = 'Refuse les Maracanas en attente dont la date est arrivée, prévient puis supprime les brouillons abandonnés';

    public function handle(CompetitionReviewService $reviews, CompetitionReviewNotifier $notifier): int
    {
        if (!Competition::reviewRequired()) {
            $this->info('Validation des Maracanas désactivée : rien à faire.');
            return self::SUCCESS;
        }

        $ttl = (int) config('competitions.draft_ttl_days');
        $warning = (int) config('competitions.draft_warning_days');

        $rejected = 0;
        Competition::with('organizer')->where('status', Competition::PENDING_REVIEW)->whereDate('start_date', '<=', today())
            ->each(function (Competition $competition) use ($reviews, &$rejected) {
                $reviews->rejectStartDatePassed($competition);
                $rejected++;
            });

        $warned = 0;
        Competition::with('organizer')->where('status', Competition::DRAFT)->whereNull('draft_warning_sent_at')
            ->where('draft_touched_at', '<=', now()->subDays($ttl - $warning))
            ->where('draft_touched_at', '>', now()->subDays($ttl))
            ->each(function (Competition $competition) use ($notifier, &$warned) {
                $competition->forceFill(['draft_warning_sent_at' => now()])->save();
                $notifier->draftExpiring($competition);
                $warned++;
            });

        $deleted = 0;
        Competition::where('status', Competition::DRAFT)->where('draft_touched_at', '<=', now()->subDays($ttl))
            ->each(function (Competition $competition) use (&$deleted) {
                if ($competition->poster_image) {
                    Storage::disk('public')->delete($competition->poster_image);
                }
                $competition->delete();
                $deleted++;
            });

        $this->info("Refusés (date arrivée) : $rejected ; brouillons prévenus : $warned ; brouillons supprimés : $deleted.");

        return self::SUCCESS;
    }
}
