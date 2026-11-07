<?php

namespace App\Services\Scheduling;

use App\Models\Competition;
use Carbon\CarbonImmutable;

/**
 * Placement des matchs dans le calendrier réel. N'écrit rien en base :
 * la même logique sert à la vraie génération et à l'estimation de la date de fin.
 *
 * Règles (documentées dans docs/planification.md, à garder identiques côté app mobile) :
 * - on parcourt les dates à partir de la date de départ, en ne gardant que les jours de match cochés ;
 * - au plus min(matches_per_day, nombre de créneaux) matchs par jour, créneaux pris dans l'ordre horaire ;
 * - en phase finale, knockout_matches_per_day abaisse cette limite (null = même limite) ;
 * - une équipe ne joue pas deux fois le même jour, ni deux jours calendaires de suite ;
 * - les matchs sont examinés dans l'ordre : le premier qui respecte les règles est placé ;
 * - un tour de phase finale commence au plus tôt 2 jours après le dernier match du tour précédent.
 */
final class SchedulePlanner
{
    public const MAX_WEEKS = 20;

    /** @var list<int> */
    private array $days;

    /** @var list<string> */
    private array $slots;

    private int $matchesPerDay;

    private int $knockoutMatchesPerDay;

    /**
     * @param list<int>    $days  jours de match (0 = dimanche … 6 = samedi)
     * @param list<string> $slots heures de début ("16:00" ou "16:00:00")
     */
    public function __construct(array $days, array $slots, int $matchesPerDay, ?int $knockoutMatchesPerDay = null)
    {
        if (empty($days) || empty($slots) || $matchesPerDay < 1) {
            throw new \Exception(
                'Impossible de générer le calendrier : la compétition doit avoir au moins un jour, un créneau horaire et matches_per_day ≥ 1.',
                422
            );
        }

        $this->days = array_values(array_unique(array_map('intval', $days)));
        sort($this->days);

        $this->slots = array_values(array_unique(array_map(fn ($slot) => substr((string) $slot, 0, 5), $slots)));
        sort($this->slots);

        $this->matchesPerDay = min($matchesPerDay, count($this->slots));
        $this->knockoutMatchesPerDay = min($knockoutMatchesPerDay ?? $this->matchesPerDay, $this->matchesPerDay);
    }

    public static function forCompetition(Competition $competition): self
    {
        return new self(
            $competition->days()->pluck('day_of_week')->all(),
            $competition->timeSlots()->pluck('start_time')->all(),
            (int) $competition->matches_per_day,
            $competition->knockout_matches_per_day
        );
    }

    /**
     * Tous les matchs d'un groupe : chaque équipe rencontre chacune des suivantes (A-B, A-C, A-D, B-C…).
     *
     * @return list<array{home_team_id: string, away_team_id: string}>
     */
    public static function roundRobin(array $teamIds): array
    {
        $teamIds = array_values($teamIds);
        $fixtures = [];

        for ($i = 0; $i < count($teamIds) - 1; $i++) {
            for ($j = $i + 1; $j < count($teamIds); $j++) {
                $fixtures[] = ['home_team_id' => $teamIds[$i], 'away_team_id' => $teamIds[$j]];
            }
        }

        return $fixtures;
    }

    /**
     * Place les matchs à partir de $from. Chaque match garde ses clés et reçoit match_date (Y-m-d) et match_time (H:i).
     *
     * @param list<array> $fixtures chaque élément contient au moins home_team_id et away_team_id
     * @param int|null $capacity matchs par jour (par défaut la limite de la phase de groupes)
     * @return list<array>
     */
    public function plan(array $fixtures, CarbonImmutable $from, ?int $capacity = null): array
    {
        $capacity ??= $this->matchesPerDay;
        $pending = array_values($fixtures);
        $placed = [];
        $teamsByDate = [];

        foreach ($this->matchDates($from->startOfDay()) as $date) {
            if (empty($pending)) {
                break;
            }

            $playedYesterday = $teamsByDate[$date->subDay()->toDateString()] ?? [];
            $playingToday = [];
            $slotIndex = 0;

            foreach ($pending as $key => $fixture) {
                if ($slotIndex >= $capacity) {
                    break;
                }

                $teams = [$fixture['home_team_id'], $fixture['away_team_id']];

                if (array_intersect($teams, $playingToday) || array_intersect($teams, $playedYesterday)) {
                    continue;
                }

                $placed[] = $fixture + [
                    'match_date' => $date->toDateString(),
                    'match_time' => $this->slots[$slotIndex],
                ];

                array_push($playingToday, ...$teams);
                unset($pending[$key]);
                $slotIndex++;
            }

            $teamsByDate[$date->toDateString()] = $playingToday;
        }

        if (!empty($pending)) {
            throw new \Exception(
                'Impossible de planifier ' . count($pending) . ' match(s) en ' . self::MAX_WEEKS
                . ' semaines. Ajoutez des jours, des créneaux horaires ou augmentez le nombre de matchs par jour.',
                422
            );
        }

        return $placed;
    }

    /**
     * Un tour de phase finale : au plus tôt 2 jours après le dernier match précédent
     * (pas de match le lendemain), et pas avant $notBefore.
     */
    public function planKnockoutRound(array $fixtures, CarbonImmutable $lastMatchDate, ?CarbonImmutable $notBefore = null): array
    {
        $from = $lastMatchDate->startOfDay()->addDays(2);

        if ($notBefore !== null && $notBefore->startOfDay()->greaterThan($from)) {
            $from = $notBefore->startOfDay();
        }

        return $this->plan($fixtures, $from, $this->knockoutMatchesPerDay);
    }

    /**
     * Semaine et jour d'un match, pour l'affichage du programme
     * (semaine 1 = les 7 premiers jours à partir de la date de début).
     *
     * @return array{day_of_week: int, week_number: int}
     */
    public static function calendarFields(CarbonImmutable $competitionStart, string $matchDate): array
    {
        $date = CarbonImmutable::parse($matchDate);

        return [
            'day_of_week' => $date->dayOfWeek,
            'week_number' => intdiv((int) $competitionStart->startOfDay()->diffInDays($date), 7) + 1,
        ];
    }

    /** @return \Generator<CarbonImmutable> */
    private function matchDates(CarbonImmutable $from): \Generator
    {
        for ($i = 0; $i < self::MAX_WEEKS * 7; $i++) {
            $date = $from->addDays($i);
            if (in_array($date->dayOfWeek, $this->days, true)) {
                yield $date;
            }
        }
    }
}
