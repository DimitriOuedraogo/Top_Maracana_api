<?php

namespace App\Filament\Support;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/** Droits de l'admin connecté au tableau de bord */
final class AdminAccess
{
    public static function isPrincipal(): bool
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->isPrincipalAdmin();
    }

    /** Lien vers la fiche utilisateur, réservée à l'administrateur principal (null pour les autres) */
    public static function userUrl(User|string|null $user): ?string
    {
        return $user !== null && self::isPrincipal() ? UserResource::getUrl('view', ['record' => $user]) : null;
    }
}
