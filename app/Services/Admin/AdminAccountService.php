<?php

namespace App\Services\Admin;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Comptes admin, gérés par l'administrateur principal : créer, désactiver, réactiver,
 * nouveau mot de passe, supprimer. L'administrateur principal lui-même n'est jamais modifiable ici.
 * Chaque action est tracée dans le journal.
 */
class AdminAccountService
{
    public function __construct(
        private AdminActionService $actions
    ) {
    }

    public function create(User $principal, string $name, string $email, string $password, string $role = User::ADMIN_COMPETITIONS): User
    {
        $this->ensurePrincipal($principal);
        $email = mb_strtolower(trim($email));

        if (!array_key_exists($role, User::ADMIN_ROLES)) {
            throw ValidationException::withMessages(['admin_role' => 'Rôle inconnu.']);
        }
        if ($email === User::principalAdminEmail()) {
            throw ValidationException::withMessages(['email' => 'Cette adresse est celle de l\'administrateur principal.']);
        }
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'Un compte utilise déjà cette adresse e-mail.']);
        }

        $admin = new User();
        $this->actions->record($principal, 'admin_created', $admin, ['email' => $email, 'role' => $role], function () use ($admin, $name, $email, $password, $role) {
            $admin->forceFill([
                'name'       => trim($name),
                'email'      => $email,
                'password'   => Hash::make($password),
                'role'       => 'admin',
                'admin_role' => $role,
            ])->save();
        });

        return $admin;
    }

    /** Désactivé : ne peut plus se connecter au tableau de bord */
    public function disable(User $principal, User $admin): void
    {
        $this->ensureManageable($principal, $admin);

        $this->actions->record($principal, 'admin_disabled', $admin, [], function () use ($admin) {
            $admin->forceFill(['blocked_at' => now(), 'blocked_reason' => 'Compte admin désactivé', 'blocked_until' => null])->save();
        });
    }

    public function enable(User $principal, User $admin): void
    {
        $this->ensureManageable($principal, $admin);

        $this->actions->record($principal, 'admin_enabled', $admin, [], function () use ($admin) {
            $admin->forceFill(['blocked_at' => null, 'blocked_reason' => null, 'blocked_until' => null])->save();
        });
    }

    public function resetPassword(User $principal, User $admin, string $password): void
    {
        $this->ensureManageable($principal, $admin);

        $this->actions->record($principal, 'admin_password_reset', $admin, [], function () use ($admin, $password) {
            $admin->forceFill(['password' => Hash::make($password), 'remember_token' => null])->save();
        });
    }

    /** Ses décisions passées restent dans le journal (sans nom) */
    public function delete(User $principal, User $admin): void
    {
        $this->ensureManageable($principal, $admin);

        $this->actions->record($principal, 'admin_deleted', $admin, ['email' => $admin->email], fn () => $admin->delete());
    }

    private function ensurePrincipal(User $user): void
    {
        if (!$user->isPrincipalAdmin()) {
            throw ValidationException::withMessages(['admin' => 'Seul l\'administrateur principal gère les comptes admin.']);
        }
    }

    private function ensureManageable(User $principal, User $admin): void
    {
        $this->ensurePrincipal($principal);

        if (!$admin->isAdmin()) {
            throw ValidationException::withMessages(['admin' => 'Ce compte n\'est pas un compte admin.']);
        }
        if ($admin->is($principal) || mb_strtolower((string) $admin->email) === User::principalAdminEmail()) {
            throw ValidationException::withMessages(['admin' => 'L\'administrateur principal ne peut pas être modifié depuis le tableau de bord.']);
        }
    }
}
