<?php

namespace App\Services\Scheduling;

/**
 * Formats de compétition : répartition en groupes et tours de phase finale.
 * Ne dépend que du nombre d'équipes, pas de leur identité.
 */
final class CompetitionFormat
{
    public const ALLOWED_TEAM_COUNTS = [4, 8, 16, 32];

    public const TEAMS_PER_GROUP = 4;

    // Nombre d'équipes encore en lice → nom du tour
    private const ROUND_NAMES = [16 => 'round_of_16', 8 => 'quarter', 4 => 'semi', 2 => 'final'];

    /**
     * Taille de chaque groupe (groupes de 4, le dernier peut être plus petit).
     *
     * @return list<int>
     */
    public static function groupSizes(int $teamCount): array
    {
        $sizes = array_fill(0, intdiv($teamCount, self::TEAMS_PER_GROUP), self::TEAMS_PER_GROUP);

        if ($teamCount % self::TEAMS_PER_GROUP > 0) {
            $sizes[] = $teamCount % self::TEAMS_PER_GROUP;
        }

        return $sizes;
    }

    /**
     * Tours de phase finale dans l'ordre (les 2 premiers de chaque groupe se qualifient).
     * Un seul groupe : pas de phase finale, le 1er du groupe gagne.
     * La petite finale, jouée avec la finale, se place juste avant elle.
     *
     * @return list<array{round: string, matches: int}>
     */
    public static function knockoutRounds(int $teamCount, bool $hasThirdPlace = false): array
    {
        $groupCount = count(self::groupSizes($teamCount));

        if (!in_array($groupCount, [2, 4, 8], true)) {
            return [];
        }

        $rounds = [];
        for ($remaining = $groupCount * 2; $remaining >= 2; $remaining = intdiv($remaining, 2)) {
            $rounds[] = ['round' => self::ROUND_NAMES[$remaining], 'matches' => intdiv($remaining, 2)];
        }

        if ($hasThirdPlace) {
            array_splice($rounds, -1, 0, [['round' => 'third_place', 'matches' => 1]]);
        }

        return $rounds;
    }

    // Un seul groupe (4 équipes) : pas de phase finale, ses réglages sont ignorés
    public static function hasKnockout(int $teamCount): bool
    {
        return $teamCount > self::TEAMS_PER_GROUP;
    }

    // Tour qui suit $round (null après la finale)
    public static function nextRound(string $round): ?string
    {
        return match ($round) {
            'round_of_16' => 'quarter',
            'quarter'     => 'semi',
            'semi'        => 'final',
            default       => null,
        };
    }

    // 2 groupes → demies, 4 → quarts, 8 → huitièmes ; 1 groupe → pas de phase finale
    public static function firstKnockoutRound(int $groupCount): ?string
    {
        return in_array($groupCount, [2, 4, 8], true) ? self::ROUND_NAMES[$groupCount * 2] : null;
    }
}
