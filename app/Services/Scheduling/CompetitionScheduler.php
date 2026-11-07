<?php

namespace App\Services\Scheduling;

use App\Models\Competition;
use Carbon\CarbonImmutable;

/**
 * Lien entre la planification et la base : date de départ effective et date de fin.
 */
class CompetitionScheduler
{
    public function __construct(
        private ScheduleEstimator $estimator
    ) {
    }

    /** Premier jour où un match peut avoir lieu : la date de début, ou demain si elle est passée. */
    public function effectiveStart(Competition $competition): CarbonImmutable
    {
        $start = CarbonImmutable::parse($competition->start_date)->startOfDay();
        $tomorrow = CarbonImmutable::tomorrow();

        return $start->greaterThan($tomorrow) ? $start : $tomorrow;
    }

    /**
     * Recalcule end_date : estimée tant que les matchs ne sont pas générés,
     * puis date du dernier match + tours de phase finale restants.
     */
    public function refreshEndDate(Competition $competition): void
    {
        $competition->update(['end_date' => $this->computeEndDate($competition)]);
    }

    private function computeEndDate(Competition $competition): ?string
    {
        if (!$competition->days()->exists() || !$competition->timeSlots()->exists()) {
            return null;
        }

        $planner = SchedulePlanner::forCompetition($competition);
        $lastMatchDate = $competition->matches()->max('match_date');

        if ($lastMatchDate === null) {
            return $this->estimator
                ->simulate((int) $competition->max_teams, $this->effectiveStart($competition), $planner, $competition->has_third_place)['end_date'];
        }

        $remaining = $this->estimator->planRemainingKnockout(
            $planner,
            (int) $competition->max_teams,
            CarbonImmutable::parse($lastMatchDate),
            $competition->matches()->distinct()->pluck('round_type')->all(),
            CarbonImmutable::tomorrow(),
            $competition->has_third_place
        );

        return $remaining
            ? ScheduleEstimator::lastDate($remaining)->toDateString()
            : CarbonImmutable::parse($lastMatchDate)->toDateString();
    }
}
