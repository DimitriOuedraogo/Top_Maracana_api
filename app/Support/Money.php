<?php

namespace App\Support;

/** Montants affichés comme dans l'app : « 5 000 FCFA » (XOF = FCFA) */
final class Money
{
    public static function fcfa(float|int|string|null $amount, string $free = 'Gratuit'): string
    {
        if ($amount === null || (float) $amount == 0.0) {
            return $free;
        }

        return number_format((float) $amount, 0, ',', ' ') . ' FCFA';
    }
}
