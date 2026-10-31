<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Développement uniquement : passage à la connexion par code secret des comptes existants.
 * Donne le code 1234 à tous les comptes (malgré la règle des codes trop faciles)
 * et oblige à le changer à la prochaine connexion.
 */
class SetDevPin extends Command
{
    protected $signature = 'users:dev-pin';

    protected $description = 'DÉVELOPPEMENT : code secret 1234 pour tous les comptes, à changer à la connexion';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Commande interdite en production.');
            return self::FAILURE;
        }

        $count = User::query()->update([
            'pin_hash'            => Hash::make('1234'),
            'must_change_pin'     => true,
            'pin_failed_attempts' => 0,
            'pin_locked_until'    => null,
        ]);

        $this->info("Code secret 1234 donné à $count compte(s), à changer à la prochaine connexion.");

        return self::SUCCESS;
    }
}
