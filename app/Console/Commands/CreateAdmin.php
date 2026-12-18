<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Crée (ou promeut) un compte admin du tableau de bord /admin. Seul moyen de créer un admin :
 * jamais depuis l'app. Si ADMIN_MFA=true, Google Authenticator est configuré à la première connexion.
 */
class CreateAdmin extends Command
{
    protected $signature = 'admin:create {email? : e-mail de connexion au tableau de bord} {--name= : nom affiché}';

    protected $description = 'Crée un compte admin pour le tableau de bord /admin';

    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email') ?? (string) $this->ask('E-mail')));
        $min = (int) config('admin.password_min_length');
        $password = (string) $this->secret("Mot de passe ($min caractères minimum)");
        $confirmation = (string) $this->secret('Confirmez le mot de passe');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            ['email' => 'required|email', 'password' => "required|string|min:$min|confirmed"],
            [
                'email.email'        => 'E-mail invalide.',
                'password.min'       => "Le mot de passe doit contenir au moins $min caractères.",
                'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            ]
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();
        if ($user && $user->role !== 'admin' && !$this->confirm("Le compte $email existe ({$user->role}). Le passer admin ?")) {
            return self::FAILURE;
        }

        $user ??= new User();
        $user->forceFill([
            'email'    => $email,
            'name'     => $this->option('name') ?: ($user->name ?? 'Admin'),
            'role'     => 'admin',
            'admin_role' => $user->admin_role ?? User::ADMIN_COMPETITIONS,
            'password' => Hash::make($password),
        ])->save();

        $this->info("Admin prêt : $email. Connectez-vous sur " . url('/admin')
            . (config('admin.mfa') ? ' et configurez Google Authenticator.' : '.'));

        return self::SUCCESS;
    }
}
