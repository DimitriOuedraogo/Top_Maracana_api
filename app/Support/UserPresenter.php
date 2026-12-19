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
            'phone'             => $user->phone,
            'phone_verified_at' => $user->phone_verified_at,
            'email'             => $user->email,
            'email_verified'    => $user->verifiedEmail() !== null,
            'pending_email'     => $user->pending_email,
            'email_prompt'      => $user->shouldPromptEmail(), // bandeau « Ajoute ton e-mail »
            'role'              => $user->role,
            'has_pin'           => $user->hasPin(),
            'must_change_pin'   => (bool) $user->must_change_pin,
            'created_at'        => $user->created_at,
        ];
    }
}
