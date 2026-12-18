<?php

namespace App\Filament\Support;

/**
 * Ressources et pages réservées à l'administrateur principal (comptes, journal, système, SMS, admins) :
 * absentes du menu et inaccessibles (403) pour un administrateur Maracanas.
 */
trait PrincipalAdminOnly
{
    public static function canAccess(): bool
    {
        return AdminAccess::isPrincipal();
    }

    /** Ressources : liste, fiche et menu */
    public static function canViewAny(): bool
    {
        return AdminAccess::isPrincipal();
    }
}
