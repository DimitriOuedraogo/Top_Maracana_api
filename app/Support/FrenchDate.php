<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Dates et heures dans le texte des notifications.
 */
final class FrenchDate
{
    /** « samedi 7 novembre », « dimanche 1er novembre » */
    public static function day($date): string
    {
        $date = CarbonImmutable::parse($date)->locale('fr');

        return $date->isoFormat('dddd') . ' ' . ($date->day === 1 ? '1er' : $date->day) . ' ' . $date->isoFormat('MMMM');
    }

    /** « 16h00 » */
    public static function time(string $time): string
    {
        return str_replace(':', 'h', substr($time, 0, 5));
    }
}
