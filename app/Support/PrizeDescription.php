<?php

namespace App\Support;

/**
 * Conversion entre les récompenses structurées (`prizes` + `prize_notes`)
 * et l'ancien format texte `prize_description` utilisé par les anciennes versions de l'app :
 *
 *     "1er: 500 000 FCFA | 2e: 250 000 FCFA + Trophée | Meilleur buteur — 25 000 FCFA | <texte libre>"
 *
 * - parse()  : ancien texte → structure (requêtes de l'ancienne app + migration des données)
 * - format() : structure → ancien texte (réponses API + colonne prize_description synchronisée)
 *
 * TODO: supprimer cette classe avec la colonne `prize_description`
 * quand plus aucune version installée de l'app ne l'utilise.
 */
final class PrizeDescription
{
    public const TYPES = ['rank', 'top_scorer', 'best_player', 'best_goalkeeper'];

    public const INDIVIDUAL_LABELS = [
        'top_scorer'      => 'Meilleur buteur',
        'best_player'     => 'Meilleur joueur',
        'best_goalkeeper' => 'Meilleur gardien',
    ];

    public const RANK_LABELS = [1 => '1er', 2 => '2e', 3 => '3e'];

    public const ITEM_MAX_LENGTH = 100;

    // Montant : "500 000", "500.000", "500000" (espaces insécables compris)
    private const NUMBER = '\d{1,3}(?:[ \x{00A0}\x{202F}.,]\d{3})+|\d+';
    private const CURRENCY = 'F\s?CFA|FCFA|XOF|F';

    /**
     * @return array{prizes: list<array{type: string, rank: ?int, amount: ?int, item: ?string}>, prize_notes: ?string}
     */
    public static function parse(?string $description): array
    {
        $prizes = [];
        $notes = [];

        foreach (explode('|', (string) $description) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $prize = self::parsePart($part, $prizes);

            // Clé inconnue, doublon, valeur vide ou lot trop long → conservé tel quel dans les notes
            if ($prize === null) {
                $notes[] = $part;
                continue;
            }

            $prizes[] = $prize;
        }

        return [
            'prizes'      => $prizes,
            'prize_notes' => $notes ? implode(' | ', $notes) : null,
        ];
    }

    public static function format(array $prizes, ?string $notes): ?string
    {
        $parts = [];

        foreach (self::sortForDisplay(self::normalize($prizes)) as $prize) {
            $value = self::formatValue($prize['amount'], $prize['item']);

            $parts[] = $prize['type'] === 'rank'
                ? self::RANK_LABELS[$prize['rank']] . ': ' . $value
                // Pas de ":" ici : l'ancienne app affiche cette partie comme texte libre
                : self::INDIVIDUAL_LABELS[$prize['type']] . ' — ' . $value;
        }

        $notes = self::soften((string) $notes);
        if ($notes !== '') {
            $parts[] = $notes;
        }

        return $parts ? implode(' | ', $parts) : null;
    }

    /**
     * Forme canonique d'un prix : toujours les 4 clés, types stricts.
     *
     * @return list<array{type: string, rank: ?int, amount: ?int, item: ?string}>
     */
    public static function normalize(?array $prizes): array
    {
        return array_values(array_map(function (array $prize) {
            $item = isset($prize['item']) ? trim((string) $prize['item']) : '';

            return [
                'type'   => $prize['type'],
                'rank'   => $prize['type'] === 'rank' ? (int) $prize['rank'] : null,
                'amount' => isset($prize['amount']) ? (int) $prize['amount'] : null,
                'item'   => $item === '' ? null : $item,
            ];
        }, $prizes ?? []));
    }

    private static function parsePart(string $part, array $alreadyParsed): ?array
    {
        if (preg_match('/^(1er|2e|3e)\s*:\s*(.*)$/iu', $part, $m)) {
            $type = 'rank';
            $rank = array_search(strtolower($m[1]), self::RANK_LABELS, true);
            $value = $m[2];
        } elseif (preg_match('/^(' . implode('|', self::INDIVIDUAL_LABELS) . ')\s*[—:]\s*(.*)$/iu', $part, $m)) {
            $type = array_search(mb_strtolower($m[1]), array_map('mb_strtolower', self::INDIVIDUAL_LABELS), true);
            $rank = null;
            $value = $m[2];
        } else {
            return null;
        }

        foreach ($alreadyParsed as $prize) {
            if ($prize['type'] === $type && $prize['rank'] === $rank) {
                return null;
            }
        }

        [$amount, $item] = self::parseValue($value);

        if (($amount === null && $item === null) || mb_strlen((string) $item) > self::ITEM_MAX_LENGTH) {
            return null;
        }

        return ['type' => $type, 'rank' => $rank, 'amount' => $amount, 'item' => $item];
    }

    /**
     * "500 000 FCFA" → [500000, null] ; "500 000 FCFA + Trophée" → [500000, "Trophée"] ;
     * "Trophée" → [null, "Trophée"]. Un nombre n'est un montant que s'il est seul
     * ou suivi d'une devise ("Trophée 2026" reste un lot).
     *
     * @return array{0: ?int, 1: ?string}
     */
    private static function parseValue(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [null, null];
        }

        if (preg_match('/^(' . self::NUMBER . ')\s*(?:' . self::CURRENCY . ')?$/iu', $value, $m)) {
            return [self::toInt($m[1]), null];
        }

        if (preg_match('/(' . self::NUMBER . ')\s*(?:' . self::CURRENCY . ')(?!\p{L})/iu', $value, $m, PREG_OFFSET_CAPTURE)) {
            $item = substr_replace($value, ' ', $m[0][1], strlen($m[0][0]));
            $item = preg_replace('/\s*\+\s*(?:\+\s*)+/u', ' + ', $item);
            $item = trim($item, " \t+,&-");

            return [self::toInt($m[1][0]), $item === '' ? null : $item];
        }

        return [null, $value];
    }

    private static function formatValue(?int $amount, ?string $item): string
    {
        $item = $item === null ? null : self::soften($item);

        if ($amount === null) {
            return (string) $item;
        }

        $money = number_format($amount, 0, '', ' ') . ' FCFA';

        return $item ? $money . ' + ' . $item : $money;
    }

    // Ordre de l'ancien format : 1er, 2e, 3e, puis les prix individuels
    private static function sortForDisplay(array $prizes): array
    {
        usort($prizes, fn (array $a, array $b) => [array_search($a['type'], self::TYPES), $a['rank']]
            <=> [array_search($b['type'], self::TYPES), $b['rank']]);

        return $prizes;
    }

    // "|" et ":" cassent le découpage de l'ancienne app : on les adoucit dans le texte généré uniquement
    private static function soften(string $text): string
    {
        $text = str_replace(['|', ':'], ['/', ' -'], $text);

        return trim(preg_replace('/[ \t]{2,}/u', ' ', $text));
    }

    private static function toInt(string $number): int
    {
        return (int) preg_replace('/\D/u', '', $number);
    }
}
