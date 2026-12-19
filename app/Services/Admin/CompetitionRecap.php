<?php

namespace App\Services\Admin;

use App\Models\Competition;
use App\Services\Scheduling\CompetitionFormat;
use App\Services\Scheduling\CompetitionScheduler;
use App\Services\Scheduling\ScheduleEstimator;
use App\Services\Scheduling\SchedulePlanner;
use App\Support\Money;
use App\Support\PrizeDescription;
use Carbon\CarbonImmutable;

/**
 * Récapitulatif d'un Maracana non publié pour l'admin qui le valide : tout ce que l'organisateur a saisi
 * (comme l'écran « Récapitulatif » de l'app), plus le planning prévu, phase par phase et jour par jour,
 * calculé avec le même algorithme que l'app et que la vraie génération des matchs.
 */
class CompetitionRecap
{
    /** Lundi en premier, comme dans l'app */
    private const DAYS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 0 => 'Dimanche'];

    private const SHORT_DAYS = [0 => 'Dim', 1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam'];

    public const PHASES = [
        'group'       => 'Phase de groupes',
        'round_of_16' => 'Huitièmes de finale',
        'quarter'     => 'Quarts de finale',
        'semi'        => 'Demi-finales',
        'third_place' => 'Petite finale',
        'final'       => 'Finale',
    ];

    public function __construct(
        private ScheduleEstimator $estimator,
        private CompetitionScheduler $scheduler
    ) {
    }

    public function build(Competition $competition): array
    {
        $competition->loadMissing(['days', 'timeSlots']);

        return [
            'missing_steps' => $competition->missingSteps(),
            'info'          => $this->info($competition),
            'teams'         => $this->teams($competition),
            'planning'      => $this->planning($competition),
            'prizes'        => $this->prizes($competition),
            'prize_notes'   => trim((string) $competition->prize_notes) ?: null,
            'forecast'      => $this->forecast($competition),
        ];
    }

    private function info(Competition $c): array
    {
        return [
            'Nom'   => $c->name,
            'Lieu'  => $c->location ?: '—',
            'Début' => $c->start_date ? self::longDate(CarbonImmutable::parse($c->start_date)) : '—',
        ];
    }

    private function teams(Competition $c): array
    {
        $ages = match (true) {
            $c->age_min && $c->age_max => "{$c->age_min} à {$c->age_max} ans",
            (bool) $c->age_min         => "{$c->age_min} ans et plus",
            (bool) $c->age_max         => "Jusqu'à {$c->age_max} ans",
            default                    => 'Tous âges',
        };

        $format = null;
        if (in_array((int) $c->max_teams, CompetitionFormat::ALLOWED_TEAM_COUNTS, true)) {
            $groups = count(CompetitionFormat::groupSizes((int) $c->max_teams));
            $format = $groups . ' groupe' . ($groups > 1 ? 's' : '') . ' de ' . CompetitionFormat::TEAMS_PER_GROUP
                . (CompetitionFormat::hasKnockout((int) $c->max_teams) ? ', puis phase finale' : ', sans phase finale');
        }

        return array_filter([
            "Nombre d'équipes"   => $c->max_teams ? "{$c->max_teams} équipes" : '—',
            'Format'             => $format,
            'Joueurs par équipe' => $c->players_per_team ? "{$c->players_per_team} joueurs" : '—',
            "Tranche d'âge"      => $ages,
            'Prix inscription'   => Money::fcfa($c->registration_fee),
        ]);
    }

    private function planning(Competition $c): array
    {
        $days = $c->days->pluck('day_of_week')->map(fn ($d) => (int) $d)->all();
        $knockout = $c->max_teams && CompetitionFormat::hasKnockout((int) $c->max_teams);
        $perDay = (int) $c->matches_per_day;
        $knockoutPerDay = $c->knockout_matches_per_day ?? $perDay;

        return [
            'rows' => array_filter([
                'Jours de match'          => $days ? implode(', ', array_values(array_intersect_key(self::DAYS, array_flip($days)))) : '—',
                'Matchs par jour'         => $perDay ? (string) $perDay : '—',
                'Phase finale'            => $knockout ? $knockoutPerDay . ' match' . ($knockoutPerDay > 1 ? 's' : '') . ' par jour' : null,
                'Petite finale'           => $knockout ? ($c->has_third_place ? 'Oui' : 'Non') : null,
            ]),
            'slots' => $c->timeSlots->sortBy('start_time')->values()
                ->map(fn ($slot) => self::hour($slot->start_time) . ' à ' . self::hour($slot->end_time))->all(),
        ];
    }

    /** @return list<array{label: string, value: string, highlight: bool}> */
    private function prizes(Competition $c): array
    {
        return array_map(fn (array $prize) => [
            'label'     => $prize['type'] === 'rank'
                ? (PrizeDescription::RANK_LABELS[$prize['rank']] ?? $prize['rank'] . 'e')
                : PrizeDescription::INDIVIDUAL_LABELS[$prize['type']],
            'value'     => PrizeDescription::formatValue($prize['amount'], $prize['item']),
            'highlight' => $prize['type'] === 'rank' && $prize['rank'] <= 2,
        ], PrizeDescription::sortForDisplay(PrizeDescription::normalize($c->prizes)));
    }

    /**
     * Planning prévu, ou la raison pour laquelle il ne peut pas être calculé.
     *
     * @return array{error: ?string, end_date?: string, total_matches?: int, match_days?: int, phases?: list<array>, days?: list<array>}
     */
    private function forecast(Competition $c): array
    {
        if ($c->days->isEmpty() || $c->timeSlots->isEmpty() || !$c->matches_per_day || !$c->start_date) {
            return ['error' => 'Planning pas encore renseigné (étape 2).'];
        }
        if (!in_array((int) $c->max_teams, CompetitionFormat::ALLOWED_TEAM_COUNTS, true)) {
            return ['error' => 'Nombre d\'équipes non pris en charge par la planification.'];
        }

        try {
            $result = $this->estimator->simulate((int) $c->max_teams, $this->scheduler->effectiveStart($c),
                SchedulePlanner::forCompetition($c), (bool) $c->has_third_place);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }

        $days = collect($result['placements'])->groupBy('match_date')->map(function ($matches, string $date) {
            $date = CarbonImmutable::parse($date);

            return [
                'date'    => self::SHORT_DAYS[$date->dayOfWeek] . ' ' . $date->format('d/m/Y'),
                'phase'   => $matches->pluck('phase')->unique()->map(fn ($p) => self::PHASES[$p] ?? $p)->implode(', '),
                'groups'  => $matches->where('phase', 'group')
                    ->map(fn ($m) => 'Groupe ' . chr(64 + (int) substr($m['home_team_id'], 1)))->unique()->values()->implode(', '),
                'times'   => $matches->pluck('match_time')->map(fn ($t) => self::hour($t))->implode(' · '),
                'matches' => $matches->count(),
            ];
        })->values()->all();

        return [
            'error'         => null,
            'end_date'      => self::longDate(CarbonImmutable::parse($result['end_date'])),
            'total_matches' => $result['total_matches'],
            'match_days'    => $result['match_days'],
            'phases'        => array_map(fn (array $phase) => [
                'label'   => self::PHASES[$phase['phase']] ?? $phase['phase'],
                'matches' => $phase['matches'],
                'dates'   => $phase['first_date'] === $phase['last_date']
                    ? self::shortDate($phase['first_date'])
                    : 'du ' . self::shortDate($phase['first_date']) . ' au ' . self::shortDate($phase['last_date']),
            ], $result['phases']),
            'days'          => $days,
        ];
    }

    private static function hour(?string $time): string
    {
        return $time ? str_replace(':', 'h', substr($time, 0, 5)) : '—';
    }

    private static function shortDate(string $date): string
    {
        $d = CarbonImmutable::parse($date);

        return self::SHORT_DAYS[$d->dayOfWeek] . ' ' . $d->format('d/m');
    }

    private static function longDate(CarbonImmutable $date): string
    {
        $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return mb_strtolower(self::DAYS[$date->dayOfWeek]) . ' ' . $date->day . ' ' . $months[$date->month - 1] . ' ' . $date->year;
    }
}
