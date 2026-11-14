<?php

namespace App\Repositories;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AuthRepository
{
    /**
     * Créer un nouvel utilisateur (numéro de téléphone + code secret, numéro à vérifier par SMS)
     */
    public function create(array $data): User
    {
        return User::forceCreate([
            'name'     => $data['name'],
            'phone'    => $data['phone'],
            'role'     => $data['role'] ?? 'team_manager',
            'pin_hash' => Hash::make((string) $data['pin']),
        ]);
    }

    /** @param string $phone numéro au format E.164 */
    public function findByPhone(string $phone): ?User
    {
        return User::where('phone', $phone)->first();
    }

    public function markPhoneAsVerified(User $user): void
    {
        $user->forceFill([
            'phone_verified_at'             => now(),
            'phone_verification_code'       => null,
            'phone_verification_expires_at' => null,
        ])->save();
    }

    /** @param string $codeHash code de réinitialisation déjà hashé */
    public function setPasswordResetCode(User $user, string $codeHash, int $ttlMinutes): void
    {
        $user->forceFill([
            'password_reset_code'       => $codeHash,
            'password_reset_expires_at' => now()->addMinutes($ttlMinutes),
        ])->save();
    }
}
