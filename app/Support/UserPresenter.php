<?php

namespace App\Support;

use App\Models\User;

/**
 * Objet user des réponses d'authentification (session, /auth/me).
 */
final class UserPresenter
{
    public static function format(User $user): array
    {
        return [
            'id'                => $user->id,
            'name'              => $user->name,
            'email'             => $user->email,
            'role'              => $user->role,
            'email_verified_at' => $user->email_verified_at,
            'has_pin'           => $user->hasPin(),
            'must_change_pin'   => (bool) $user->must_change_pin,
            'created_at'        => $user->created_at,
        ];
    }
}
