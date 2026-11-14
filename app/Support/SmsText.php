<?php

namespace App\Support;

/**
 * Longueur réelle d'un SMS. Alphabet GSM-7 : 160 caractères (153 par partie au-delà).
 * Un seul caractère hors GSM-7 (ê, ô, ç, emoji…) fait passer tout le SMS en Unicode :
 * 70 caractères (67 par partie), donc souvent 2 SMS facturés.
 */
final class SmsText
{
    /** Alphabet GSM 03.38 de base (é, è, à, ù, É, Ç… y figurent ; ê, â, ô, ç, î, û non) */
    private const GSM7 = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** Caractères de l'extension GSM-7 : comptent double */
    private const GSM7_EXTENDED = "^{}\\[~]|€";

    /** Caractères courants hors GSM-7 → équivalent GSM-7 */
    private const TRANSLITERATION = [
        'ê' => 'e', 'ë' => 'e', 'â' => 'a', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ç' => 'c', 'á' => 'a', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'Ê' => 'E', 'Ë' => 'E', 'È' => 'E', 'Â' => 'A', 'À' => 'A', 'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Û' => 'U', 'Ù' => 'U',
        'œ' => 'oe', 'Œ' => 'OE', '’' => "'", '‘' => "'", '«' => '"', '»' => '"', '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...',
        "\u{00A0}" => ' ', "\u{202F}" => ' ', '•' => '*',
    ];

    public static function isGsm7(string $text): bool
    {
        foreach (mb_str_split($text) as $char) {
            if (!str_contains(self::GSM7, $char) && !str_contains(self::GSM7_EXTENDED, $char)) {
                return false;
            }
        }

        return true;
    }

    /** Nombre d'unités facturées (GSM-7) ou de caractères (Unicode) */
    public static function length(string $text): int
    {
        if (!self::isGsm7($text)) {
            return mb_strlen($text);
        }

        $length = 0;
        foreach (mb_str_split($text) as $char) {
            $length += str_contains(self::GSM7_EXTENDED, $char) ? 2 : 1;
        }

        return $length;
    }

    /** Nombre de SMS facturés */
    public static function segments(string $text): int
    {
        $length = self::length($text);
        [$single, $part] = self::isGsm7($text) ? [160, 153] : [70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $part);
    }

    /** Remplace les caractères hors GSM-7 courants (ê → e, ’ → '…) ; les autres deviennent « ? » */
    public static function toGsm7(string $text): string
    {
        $text = strtr($text, self::TRANSLITERATION);

        return implode('', array_map(
            fn (string $char) => str_contains(self::GSM7, $char) || str_contains(self::GSM7_EXTENDED, $char) ? $char : '?',
            mb_str_split($text)
        ));
    }

    /** Coupe un nom trop long pour garder le SMS en une seule partie */
    public static function shorten(string $text, int $max): string
    {
        $text = trim($text);

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)) . '.';
    }
}
