<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AuthRepository
{
    /**
     * Créer un nouvel utilisateur (connexion par code secret, plus de mot de passe)
     */
    public function create(array $data): User
    {
        return User::forceCreate([
            'name'     => $data['name'],
            'email'    => $data['email'],
            'role'     => $data['role'] ?? 'team_manager',
            'pin_hash' => Hash::make((string) $data['pin']),
        ]);
    }

    /**
     * Trouver un utilisateur par email
     */
    public function findByEmail(string $email): ?User
    {
        return User::where('email', $email)->first();
    }

    /**
     * Trouver un utilisateur par ID
     */
    public function findById(int $id): ?User
    {
        return User::find($id);
    }

    /**
     * Sauvegarder le code OTP de vérification d'email (expire dans 10 min)
     */
    public function setEmailVerificationCode(User $user, string $code): void
    {
        $user->update([
            'email_verification_code'        => $code,
            'email_verification_expires_at'  => now()->addMinutes(10),
        ]);
    }

    /**
     * Marquer l'email comme vérifié et effacer l'OTP
     */
    public function markEmailAsVerified(User $user): void
    {
        $user->update([
            'email_verified_at'              => now(),
            'email_verification_code'        => null,
            'email_verification_expires_at'  => null,
        ]);
    }

    /**
     * Sauvegarder le code OTP de réinitialisation du mot de passe (expire dans 10 min)
     */
    public function setPasswordResetCode(User $user, string $code): void
    {
        $user->update([
            'password_reset_code'        => $code,
            'password_reset_expires_at'  => now()->addMinutes(10),
        ]);
    }

}