<?php

namespace Tests\Unit;

use App\Services\Scheduling\CompetitionFormat;
use App\Services\Scheduling\ScheduleEstimator;
use App\Services\Scheduling\SchedulePlanner;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SchedulePlannerTest extends TestCase
{
    public static function referenceCases(): array
    {
        $file = json_decode(file_get_contents(__DIR__ . '/../Fixtures/schedule-cases.json'), true);

        return array_combine(array_column($file['cases'], 'name'), array_map(fn ($c) => [$c], $file['cases']));
    }

    // Les mêmes cas sont vérifiés par l'app mobile : ils garantissent que les deux calculs restent identiques
    #[DataProvider('referenceCases')]
    public function test_cas_de_reference(array $case): void
    {
        $input = $case['input'];
        $simulate = fn () => (new ScheduleEstimator())->simulate(
            $input['max_teams'],
            CarbonImmutable::parse($input['start_date']),
            new SchedulePlanner($input['days'], $input['time_slots'], $input['matches_per_day'], $input['knockout_matches_per_day'] ?? null),
            $input['has_third_place'] ?? false
        );

        if (isset($case['expected_error'])) {
            $this->expectExceptionCode(422);
            $simulate();
            return;
        }

        $result = $simulate();
        $expected = $case['expected'];

        $this->assertSame($expected['end_date'], $result['end_date']);
        $this->assertSame($expected['total_matches'], $result['total_matches']);
        $this->assertSame($expected['match_days'], $result['match_days']);
        $this->assertSame($expected['phases'], $result['phases']);
        $this->assertSame($expected['placements'], array_map(fn ($p) => [
            'phase' => $p['phase'],
            'home'  => $p['home_team_id'],
            'away'  => $p['away_team_id'],
            'date'  => $p['match_date'],
            'time'  => $p['match_time'],
        ], $result['placements']));
    }

    public function test_une_equipe_ne_joue_jamais_deux_jours_de_suite_ni_deux_fois_le_meme_jour(): void
    {
        $result = (new ScheduleEstimator())->simulate(
            16,
            CarbonImmutable::parse('2026-11-02'),
            new SchedulePlanner([0, 1, 2, 3, 4, 5, 6], ['17:00', '19:00', '21:00'], 3)
        );

        $datesByTeam = [];
        foreach ($result['placements'] as $p) {
            foreach ([$p['home_team_id'], $p['away_team_id']] as $team) {
                $this->assertNotContains($p['match_date'], $datesByTeam[$team] ?? [], "$team joue deux fois le {$p['match_date']}");
                $datesByTeam[$team][] = $p['match_date'];
            }
        }

        foreach ($datesByTeam as $team => $dates) {
            sort($dates);
            for ($i = 1; $i < count($dates); $i++) {
                $gap = CarbonImmutable::parse($dates[$i - 1])->diffInDays(CarbonImmutable::parse($dates[$i]));
                $this->assertGreaterThanOrEqual(2, $gap, "$team joue le {$dates[$i - 1]} puis le {$dates[$i]}");
            }
        }
    }

    public function test_capacite_limitee_par_le_nombre_de_creneaux(): void
    {
        // 3 matchs demandés mais 2 créneaux : jamais plus de 2 matchs par jour
        $placements = (new SchedulePlanner([6], ['18:00', '16:00'], 3))
            ->plan(SchedulePlanner::roundRobin(['A', 'B', 'C', 'D', 'E', 'F']), CarbonImmutable::parse('2026-11-07'));

        $perDay = array_count_values(array_column($placements, 'match_date'));
        $this->assertLessThanOrEqual(2, max($perDay));
        $this->assertSame(['16:00', '18:00'], array_slice(array_column($placements, 'match_time'), 0, 2));
    }

    public function test_tour_de_phase_finale_au_plus_tot_deux_jours_apres(): void
    {
        $planner = new SchedulePlanner([6, 0], ['16:00'], 1);
        $fixtures = [['home_team_id' => 'A', 'away_team_id' => 'B']];

        // Dernier match samedi 21 → pas le dimanche 22 → samedi 28
        $this->assertSame('2026-11-28', $planner->planKnockoutRound($fixtures, CarbonImmutable::parse('2026-11-21'))[0]['match_date']);

        // Contrainte "pas avant" (génération réelle tardive)
        $this->assertSame('2026-12-05', $planner->planKnockoutRound(
            $fixtures,
            CarbonImmutable::parse('2026-11-21'),
            CarbonImmutable::parse('2026-12-01')
        )[0]['match_date']);
    }

    public function test_limite_de_matchs_par_jour_en_phase_finale(): void
    {
        $fixtures = [['home_team_id' => 'A', 'away_team_id' => 'B'], ['home_team_id' => 'C', 'away_team_id' => 'D']];
        $last = CarbonImmutable::parse('2026-11-21');
        $placed = fn (?int $limit, int $matchesPerDay = 2) => array_map(
            fn ($p) => $p['match_date'] . ' ' . $p['match_time'],
            (new SchedulePlanner([6], ['16:00', '18:00', '20:00'], $matchesPerDay, $limit))->planKnockoutRound($fixtures, $last)
        );

        // Null : même limite que la phase de groupes
        $this->assertSame(['2026-11-28 16:00', '2026-11-28 18:00'], $placed(null));
        // 1 match par jour : premier créneau, un match par journée
        $this->assertSame(['2026-11-28 16:00', '2026-12-05 16:00'], $placed(1));
        // Jamais au-dessus de matches_per_day
        $this->assertSame(['2026-11-28 16:00', '2026-12-05 16:00'], $placed(3, 1));

        // La phase de groupes garde sa limite
        $groups = (new SchedulePlanner([6], ['16:00', '18:00'], 2, 1))->plan($fixtures, $last);
        $this->assertSame(['2026-11-21', '2026-11-21'], array_column($groups, 'match_date'));
    }

    public function test_petite_finale_placee_avec_la_finale(): void
    {
        $placed = function (array $days, ?int $limit) {
            $result = (new ScheduleEstimator())->simulate(8, CarbonImmutable::parse('2026-11-07'), new SchedulePlanner($days, ['16:00', '18:00'], 2, $limit), true);

            return array_map(fn ($p) => [$p['phase'], $p['match_date'], $p['match_time']], array_slice($result['placements'], -2));
        };

        // Capacité suffisante : même jour, la petite finale d'abord
        $this->assertSame([['third_place', '2026-12-05', '16:00'], ['final', '2026-12-05', '18:00']], $placed([6, 0], null));
        // 1 match par jour : la petite finale la veille de la finale
        $this->assertSame([['third_place', '2026-12-05', '16:00'], ['final', '2026-12-06', '16:00']], $placed([6, 0], 1));
    }

    public function test_configuration_incomplete_refusee(): void
    {
        $this->expectExceptionCode(422);
        new SchedulePlanner([], ['16:00'], 1);
    }

    public function test_formats(): void
    {
        $this->assertSame([], CompetitionFormat::knockoutRounds(4));
        $this->assertSame(
            [['round' => 'semi', 'matches' => 2], ['round' => 'final', 'matches' => 1]],
            CompetitionFormat::knockoutRounds(8)
        );
        $this->assertSame(
            ['round_of_16', 'quarter', 'semi', 'final'],
            array_column(CompetitionFormat::knockoutRounds(32), 'round')
        );
        $this->assertNull(CompetitionFormat::firstKnockoutRound(1));
        $this->assertSame([], CompetitionFormat::knockoutRounds(4, true));
        $this->assertSame(['semi', 'third_place', 'final'], array_column(CompetitionFormat::knockoutRounds(8, true), 'round'));
    }
}
