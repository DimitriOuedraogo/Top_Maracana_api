<?php

namespace App\Console\Commands;

use App\Services\Scheduling\ScheduleEstimator;
use App\Services\Scheduling\SchedulePlanner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Régénère tests/Fixtures/schedule-cases.json à partir du planificateur.
 * Le fichier ne se modifie jamais à la main : un nouveau cas s'ajoute dans CASES.
 */
class GenerateScheduleCases extends Command
{
    private const FILE = 'tests/Fixtures/schedule-cases.json';

    private const DESCRIPTION = 'Cas de référence de la planification (backend PHP et app mobile). Générés par le planificateur du backend ; voir docs/planification.md.';

    /** Nom du cas → entrées. knockout_matches_per_day absent = null, has_third_place absent = false. */
    private const CASES = [
        '4 équipes, samedi + dimanche, 2 matchs/jour' => ['max_teams' => 4, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2],
        '4 équipes, dimanche seul, 2 matchs/jour' => ['max_teams' => 4, 'start_date' => '2026-11-01', 'days' => [0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2],
        '4 équipes, dimanche seul, 1 match/jour' => ['max_teams' => 4, 'start_date' => '2026-11-01', 'days' => [0], 'time_slots' => ['16:00'], 'matches_per_day' => 1],
        '4 équipes, lundi + jeudi, début un mercredi' => ['max_teams' => 4, 'start_date' => '2026-11-04', 'days' => [1, 4], 'time_slots' => ['18:00', '20:00'], 'matches_per_day' => 2],
        '8 équipes, samedi + dimanche, 2 matchs/jour' => ['max_teams' => 8, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2],
        '8 équipes, samedi + dimanche, créneaux saisis dans le désordre' => ['max_teams' => 8, 'start_date' => '2026-11-01', 'days' => [0, 6], 'time_slots' => ['18:00', '16:00'], 'matches_per_day' => 2],
        '8 équipes, samedi seul, 4 matchs/jour' => ['max_teams' => 8, 'start_date' => '2026-11-07', 'days' => [6], 'time_slots' => ['10:00', '12:00', '14:00', '16:00'], 'matches_per_day' => 4],
        '8 équipes, vendredi + samedi + dimanche, 3 matchs/jour' => ['max_teams' => 8, 'start_date' => '2026-11-06', 'days' => [5, 6, 0], 'time_slots' => ['14:00', '16:00', '18:00'], 'matches_per_day' => 3],
        '16 équipes, samedi + dimanche, 3 matchs/jour' => ['max_teams' => 16, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['14:00', '16:00', '18:00'], 'matches_per_day' => 3],
        '16 équipes, tous les jours, 2 matchs/jour' => ['max_teams' => 16, 'start_date' => '2026-11-02', 'days' => [0, 1, 2, 3, 4, 5, 6], 'time_slots' => ['17:00', '19:00'], 'matches_per_day' => 2],
        '32 équipes, samedi + dimanche, 6 matchs/jour' => ['max_teams' => 32, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['08:00', '10:00', '12:00', '14:00', '16:00', '18:00'], 'matches_per_day' => 6],
        '32 équipes, dimanche seul, 1 match/jour (trop long → erreur)' => ['max_teams' => 32, 'start_date' => '2026-11-01', 'days' => [0], 'time_slots' => ['16:00'], 'matches_per_day' => 1],

        // Limite de matchs par jour en phase finale
        '8 équipes, samedi seul, 2 matchs/jour, phase finale 1 match/jour' => ['max_teams' => 8, 'start_date' => '2026-11-07', 'days' => [6], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'knockout_matches_per_day' => 1],
        '8 équipes, samedi seul, 2 matchs/jour, phase finale null (repli)' => ['max_teams' => 8, 'start_date' => '2026-11-07', 'days' => [6], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'knockout_matches_per_day' => null],
        '16 équipes, samedi + dimanche, 3 matchs/jour, phase finale 2 matchs/jour' => ['max_teams' => 16, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['14:00', '16:00', '18:00'], 'matches_per_day' => 3, 'knockout_matches_per_day' => 2],
        '8 équipes, samedi seul, 1 match/jour, limite phase finale trop haute (plafonnée)' => ['max_teams' => 8, 'start_date' => '2026-11-07', 'days' => [6], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 1, 'knockout_matches_per_day' => 2],
        '4 équipes, samedi + dimanche, limite phase finale ignorée' => ['max_teams' => 4, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'knockout_matches_per_day' => 1],

        // Petite finale
        '8 équipes, samedi + dimanche, 2 matchs/jour, petite finale le même jour' => ['max_teams' => 8, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'has_third_place' => true],
        '8 équipes, samedi + dimanche, phase finale 1 match/jour, petite finale la veille' => ['max_teams' => 8, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'knockout_matches_per_day' => 1, 'has_third_place' => true],
        '8 équipes, samedi seul, phase finale 1 match/jour, petite finale le samedi précédent' => ['max_teams' => 8, 'start_date' => '2026-11-07', 'days' => [6], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'knockout_matches_per_day' => 1, 'has_third_place' => true],
        '16 équipes, samedi + dimanche, 3 matchs/jour, petite finale désactivée' => ['max_teams' => 16, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['14:00', '16:00', '18:00'], 'matches_per_day' => 3, 'has_third_place' => false],
        '32 équipes, samedi + dimanche, 6 matchs/jour, phase finale 2 matchs/jour, petite finale' => ['max_teams' => 32, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['08:00', '10:00', '12:00', '14:00', '16:00', '18:00'], 'matches_per_day' => 6, 'knockout_matches_per_day' => 2, 'has_third_place' => true],
        '4 équipes, samedi + dimanche, petite finale ignorée' => ['max_teams' => 4, 'start_date' => '2026-11-01', 'days' => [6, 0], 'time_slots' => ['16:00', '18:00'], 'matches_per_day' => 2, 'has_third_place' => true],
    ];

    protected $signature = 'schedule:generate-cases';

    protected $description = 'Régénère les cas de référence de la planification (tests/Fixtures/schedule-cases.json)';

    public function handle(ScheduleEstimator $estimator): int
    {
        $cases = [];

        foreach (self::CASES as $name => $input) {
            $cases[] = ['name' => $name, 'input' => $input] + $this->outcome($estimator, $input);
        }

        $json = json_encode(['description' => self::DESCRIPTION, 'cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents(base_path(self::FILE), $json . "\n");

        $this->info(count($cases) . ' cas écrits dans ' . self::FILE);

        return self::SUCCESS;
    }

    private function outcome(ScheduleEstimator $estimator, array $input): array
    {
        try {
            $result = $estimator->simulate(
                $input['max_teams'],
                CarbonImmutable::parse($input['start_date']),
                new SchedulePlanner($input['days'], $input['time_slots'], $input['matches_per_day'], $input['knockout_matches_per_day'] ?? null),
                $input['has_third_place'] ?? false
            );
        } catch (\Exception $e) {
            if ($e->getCode() !== 422) {
                throw $e;
            }

            return ['expected_error' => 'schedule_too_long'];
        }

        return ['expected' => [
            'end_date'      => $result['end_date'],
            'total_matches' => $result['total_matches'],
            'match_days'    => $result['match_days'],
            'phases'        => $result['phases'],
            'placements'    => array_map(fn ($p) => [
                'phase' => $p['phase'],
                'home'  => $p['home_team_id'],
                'away'  => $p['away_team_id'],
                'date'  => $p['match_date'],
                'time'  => $p['match_time'],
            ], $result['placements']),
        ]];
    }
}
