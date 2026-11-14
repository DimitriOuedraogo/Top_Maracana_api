<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;

/**
 * Comptes créés avant le passage au téléphone : leur donner un numéro, déjà vérifié (aucun SMS envoyé).
 * Utilisable en production.
 */
class SetUserPhone extends Command
{
    protected $signature = 'users:set-phone {email : e-mail du compte existant} {phone : numéro, ex. 70123456 ou +22670123456}';

    protected $description = 'Donne un numéro de téléphone déjà vérifié à un compte existant (aucun SMS envoyé)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (!$user) {
            $this->error('Aucun compte avec cet e-mail.');
            return self::FAILURE;
        }

        $parsed = PhoneNumber::parse($this->argument('phone'));
        if ($parsed['phone'] === null) {
            $this->error($parsed['error'] === PhoneNumber::COUNTRY_NOT_ALLOWED
                ? 'Seuls les numéros de ces pays sont acceptés : ' . PhoneNumber::allowedCountryNames() . '.'
                : 'Numéro de téléphone invalide. Exemple : 70 12 34 56.');
            return self::FAILURE;
        }

        $owner = User::where('phone', $parsed['phone'])->where('id', '!=', $user->id)->first();
        if ($owner !== null) {
            $this->error('Ce numéro est déjà utilisé par un autre compte (' . ($owner->email ?? $owner->name) . ').');
            return self::FAILURE;
        }

        $user->forceFill([
            'phone'                         => $parsed['phone'],
            'phone_verified_at'             => now(),
            'phone_verification_code'       => null,
            'phone_verification_expires_at' => null,
        ])->save();

        $this->info("{$user->email} → {$parsed['phone']} (vérifié)");

        return self::SUCCESS;
    }
}
