<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;

/**
 * Calendrier simulé avec des équipes fictives, pour estimer la date de fin
 * avant que les équipes soient connues. Même placement que la vraie génération.
 */
final class ScheduleEstimator
{
    /**
     * @return array{
     *     end_date: string,
     *     total_matches: int,
     *     match_days: int,
     *     phases: list<array{phase: string, matches: int, first_date: string, last_date: string}>,
     *     placements: list<array>
     * }
     */
    public function simulate(int $teamCount, CarbonImmutable $startDate, SchedulePlanner $planner, bool $hasThirdPlace = false): array
    {
        $fixtures = [];
        foreach (CompetitionFormat::groupSizes($teamCount) as $g => $size) {
            $teams = array_map(fn ($t) => 'G' . ($g + 1) . 'T' . $t, range(1, $size));
            $fixtures = array_merge($fixtures, SchedulePlanner::roundRobin($teams));
        }

        $placements = array_map(fn ($p) => $p + ['phase' => 'group'], $planner->plan($fixtures, $startDate));

        $placements = array_merge($placements, $this->planRemainingKnockout(
            $planner,
            $teamCount,
            self::lastDate($placements),
            [],
            null,
            $hasThirdPlace
        ));

        $phases = [];
        foreach ($placements as $p) {
            $phase = &$phases[$p['phase']];
            $phase['phase'] = $p['phase'];
            $phase['matches'] = ($phase['matches'] ?? 0) + 1;
            $phase['first_date'] ??= $p['match_date'];
            $phase['last_date'] = $p['match_date'];
            unset($phase);
        }

        return [
            'end_date'      => self::lastDate($placements)->toDateString(),
            'total_matches' => count($placements),
            'match_days'    => count(array_unique(array_column($placements, 'match_date'))),
            'phases'        => array_values($phases),
            'placements'    => $placements,
        ];
    }

    /**
     * Tours de phase finale pas encore générés, placés à la suite de $lastMatchDate.
     *
     * @param list<string> $existingRounds tours déjà présents en base
     */
    public function planRemainingKnockout(
        SchedulePlanner $planner,
        int $teamCount,
        CarbonImmutable $lastMatchDate,
        array $existingRounds,
        ?CarbonImmutable $notBefore = null,
        bool $hasThirdPlace = false
    ): array {
        $placements = [];
        $fixtures = [];

        foreach (CompetitionFormat::knockoutRounds($teamCount, $hasThirdPlace) as $round) {
            if (in_array($round['round'], $existingRounds, true)) {
                continue;
            }

            for ($m = 1; $m <= $round['matches']; $m++) {
                $fixtures[] = [
                    'home_team_id' => "{$round['round']}-{$m}-home",
                    'away_team_id' => "{$round['round']}-{$m}-away",
                    'phase'        => $round['round'],
                ];
            }

            // La petite finale et la finale se planifient ensemble, la petite finale d'abord
            if ($round['round'] === 'third_place') {
                continue;
            }

            $roundPlacements = $planner->planKnockoutRound($fixtures, $lastMatchDate, $notBefore);
            $lastMatchDate = self::lastDate($roundPlacements);
            $placements = array_merge($placements, $roundPlacements);
            $fixtures = [];
        }

        return $placements;
    }

    public static function lastDate(array $placements): CarbonImmutable
    {
        return CarbonImmutable::parse(max(array_column($placements, 'match_date')));
    }
}
