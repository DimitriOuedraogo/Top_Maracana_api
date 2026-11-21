<?php

namespace App\Services\Admin;

use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\FailedJob;
use App\Models\SmsMessage;
use App\Models\User;
use App\Models\UserSanction;
use App\Services\FcmService;
use App\Services\NotificationService;
use App\Services\SecurityService;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Actions du tableau de bord admin. Chacune est enregistrée dans le journal (admin_actions)
 * dans la même transaction : une action sans trace est impossible.
 */
class AdminActionService
{
    public function __construct(
        private NotificationService $notifications,
        private FcmService $fcm
    ) {
    }

    // ── Comptes ───────────────────────────────────────────────

    /** Avertissement : notifié à l'utilisateur et gardé dans l'historique, sans effet sur le compte */
    public function warnUser(User $admin, User $user, string $reason): void
    {
        $this->run($admin, 'user_warned', $user, ['reason' => $reason], function () use ($admin, $user, $reason) {
            UserSanction::create(['user_id' => $user->id, 'admin_id' => $admin->id, 'type' => UserSanction::WARNING, 'reason' => $reason]);
        });

        $this->notifyUser($user, 'account_warning', 'Avertissement', "L'équipe Top Maracana t'adresse un avertissement : $reason");
    }

    /**
     * Suspension : refusée à la connexion et sur toutes les routes connectées (403 account_blocked).
     * Avec $until, elle est levée automatiquement à cette date.
     */
    public function suspendUser(User $admin, User $user, string $reason, ?\DateTimeInterface $until = null): void
    {
        if ($user->is($admin)) {
            throw ValidationException::withMessages(['reason' => 'Vous ne pouvez pas suspendre votre propre compte.']);
        }
        if ($until !== null && now()->greaterThanOrEqualTo($until)) {
            throw ValidationException::withMessages(['until' => 'La date de fin de suspension doit être dans le futur.']);
        }

        $type = $until ? UserSanction::TEMPORARY : UserSanction::PERMANENT;
        $details = ['reason' => $reason, 'type' => $type] + ($until ? ['until' => $until->format('Y-m-d H:i')] : []);

        $this->run($admin, 'user_blocked', $user, $details, function () use ($admin, $user, $reason, $until, $type) {
            $user->forceFill(['blocked_at' => now(), 'blocked_reason' => $reason, 'blocked_until' => $until, 'fcm_token' => null])->save();
            UserSanction::create(['user_id' => $user->id, 'admin_id' => $admin->id, 'type' => $type, 'reason' => $reason, 'ends_at' => $until]);
        });
    }

    /** Levée anticipée d'une suspension */
    public function unblockUser(User $admin, User $user): void
    {
        $this->run($admin, 'user_unblocked', $user, ['previous_reason' => $user->blocked_reason], function () use ($admin, $user) {
            UserSanction::where('user_id', $user->id)->where('type', '!=', UserSanction::WARNING)->whereNull('lifted_at')
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->update(['lifted_at' => now(), 'lifted_by' => $admin->id]);
            $user->forceFill(['blocked_at' => null, 'blocked_reason' => null, 'blocked_until' => null])->save();
        });
    }

    /** Code secret bloqué après 5 erreurs : débloqué sans attendre les 15 minutes */
    public function unlockPin(User $admin, User $user): void
    {
        $this->run($admin, 'user_pin_unlocked', $user, [], function () use ($user) {
            $user->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => null])->save();
        });
    }

    /** Tous les téléphones de confiance : le prochain devra être vérifié par SMS */
    public function revokeDevices(User $admin, User $user): void
    {
        $count = $user->devices()->active()->count();

        $this->run($admin, 'user_devices_revoked', $user, ['devices' => $count], fn () => SecurityService::revokeAllDevices($user));
    }

    /** Mêmes règles que l'app (format, pays, unicité) ; le nouveau numéro est considéré comme vérifié */
    public function changePhone(User $admin, User $user, string $phone): void
    {
        $parsed = PhoneNumber::parse($phone);
        if ($parsed['phone'] === null) {
            throw ValidationException::withMessages(['phone' => $parsed['error'] === PhoneNumber::COUNTRY_NOT_ALLOWED
                ? 'Seuls les numéros de ces pays sont acceptés : ' . PhoneNumber::allowedCountryNames() . '.'
                : 'Numéro de téléphone invalide. Exemple : 70 12 34 56.']);
        }
        if (User::where('phone', $parsed['phone'])->whereKeyNot($user->id)->exists()) {
            throw ValidationException::withMessages(['phone' => 'Ce numéro est déjà utilisé par un autre compte.']);
        }

        $this->run($admin, 'user_phone_changed', $user, ['from' => $user->phone, 'to' => $parsed['phone']], function () use ($user, $parsed) {
            $user->forceFill([
                'phone'                         => $parsed['phone'],
                'phone_verified_at'             => now(),
                'phone_verification_code'       => null,
                'phone_verification_expires_at' => null,
            ])->save();
        });
    }

    /** Supprime les demandes de SMS des dernières 24 h pour ce numéro (le crédit consommé ne change pas) */
    public function resetSmsCounter(User $admin, User $user): int
    {
        if (!$user->phone) {
            throw ValidationException::withMessages(['phone' => 'Ce compte n\'a pas de numéro de téléphone.']);
        }

        $requests = SmsMessage::where('phone', $user->phone)->where('created_at', '>', now()->subDay());
        $count = (clone $requests)->count();

        $this->run($admin, 'user_sms_counter_reset', $user, ['phone' => $user->phone, 'requests_removed' => $count], fn () => $requests->delete());

        return $count;
    }

    // ── Compétitions ──────────────────────────────────────────

    public function setCompetitionVerified(User $admin, Competition $competition, bool $verified): void
    {
        $this->run($admin, $verified ? 'competition_verified' : 'competition_unverified', $competition, [], function () use ($competition, $verified) {
            $competition->forceFill(['is_verified' => $verified])->save();
        });
    }

    /** Masquée : absente de la liste publique, détail réservé à l'organisateur, qui est prévenu */
    public function hideCompetition(User $admin, Competition $competition, string $reason): void
    {
        $this->run($admin, 'competition_hidden', $competition, ['reason' => $reason], function () use ($competition, $reason) {
            $competition->forceFill(['hidden_at' => now(), 'hidden_reason' => $reason])->save();
        });

        $this->notifyOrganizer($competition, 'Tournoi masqué', "Ton tournoi {$competition->name} a été masqué par l'équipe Top Maracana. Motif : $reason");
    }

    public function unhideCompetition(User $admin, Competition $competition): void
    {
        $this->run($admin, 'competition_unhidden', $competition, ['previous_reason' => $competition->hidden_reason], function () use ($competition) {
            $competition->forceFill(['hidden_at' => null, 'hidden_reason' => null])->save();
        });

        $this->notifyOrganizer($competition, 'Tournoi de nouveau visible', "Ton tournoi {$competition->name} est de nouveau visible par tous.");
    }

    // ── Tâches en échec ───────────────────────────────────────

    /** Remise dans la file d'attente (jamais pour un SMS de code : expiré et payé à chaque envoi) */
    public function retryFailedJob(User $admin, FailedJob $job): void
    {
        if (!$job->isRetryable()) {
            throw ValidationException::withMessages(['job' => 'Un SMS de code ne se relance pas : il a expiré, et l\'utilisateur peut en redemander un depuis l\'app.']);
        }

        $this->run($admin, 'job_retried', $job, ['job' => $job->jobClass(), 'error' => $job->errorSummary()],
            fn () => Artisan::call('queue:retry', ['id' => [$job->uuid]]));
    }

    public function deleteFailedJob(User $admin, FailedJob $job): void
    {
        $this->run($admin, 'job_deleted', $job, ['job' => $job->jobClass(), 'error' => $job->errorSummary()],
            fn () => Artisan::call('queue:forget', ['id' => $job->uuid]));
    }

    // ── Outils ────────────────────────────────────────────────

    /** Notification in-app + push à un utilisateur ; une erreur d'envoi n'annule pas l'action */
    private function notifyUser(User $user, string $type, string $title, string $body, array $data = []): void
    {
        try {
            $notification = $this->notifications->create($user->id, $type, $title, $body, $data, 'user.' . $user->id);
            $this->fcm->send($user->fcm_token ?? '', $title, $body, ['type' => $type, 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification admin non envoyée', ['user_id' => $user->id, 'type' => $type, 'error' => $e->getMessage()]);
        }
    }

    /** Applique un changement et l'enregistre dans le journal, dans la même transaction (aussi pour CompetitionOperations) */
    public function record(User $admin, string $action, Model $subject, array $details, callable $change): void
    {
        $this->run($admin, $action, $subject, $details, $change);
    }

    private function run(User $admin, string $action, Model $subject, array $details, callable $change): void
    {
        DB::transaction(function () use ($admin, $action, $subject, $details, $change) {
            $change();

            AdminAction::create([
                'admin_id'      => $admin->id,
                'action'        => $action,
                'subject_type'  => $subject->getMorphClass(),
                'subject_id'    => (string) $subject->getKey(),
                'subject_label' => $subject instanceof \App\Models\GameMatch
                    ? $subject->loadMissing(['homeTeam', 'awayTeam'])->homeTeam?->name . ' – ' . $subject->awayTeam?->name
                    : ($subject->name ?? (string) $subject->getKey()),
                'details'       => $details ?: null,
                'ip'            => request()?->ip(),
            ]);
        });
    }

    /** Notification in-app + push ; une erreur d'envoi n'annule pas l'action */
    private function notifyOrganizer(Competition $competition, string $title, string $body): void
    {
        try {
            $organizer = $competition->organizer;
            $data = ['competition_id' => $competition->id];
            $notification = $this->notifications->create($organizer->id, 'competition_moderated', $title, $body, $data, 'organizer.' . $organizer->id);
            $this->fcm->send($organizer->fcm_token ?? '', $title, $body, ['type' => 'competition_moderated', 'notification_id' => $notification->id] + $data);
        } catch (\Throwable $e) {
            Log::error('Notification de modération non envoyée', ['competition_id' => $competition->id, 'error' => $e->getMessage()]);
        }
    }
}
