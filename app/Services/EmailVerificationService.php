<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\UserPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * E-mail facultatif du compte, vérifié par un code à 6 chiffres envoyé à l'adresse.
 * L'adresse n'est enregistrée sur le compte (users.email) qu'après la vérification : personne ne peut
 * bloquer l'adresse d'un autre en la tapant sans la confirmer. Jamais l'adresse d'un autre compte, admins compris.
 */
class EmailVerificationService
{
    public const CODE_TTL_MINUTES = 15;
    public const RESEND_AFTER_SECONDS = 60;
    public const MAX_CODES_PER_DAY = 5;
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private UserMailer $mailer
    ) {
    }

    /** Nouvelle adresse (ou changement d'adresse) : envoie un code ; l'ancienne adresse reste active jusqu'à la vérification */
    public function request(User $user, string $email): array
    {
        $email = mb_strtolower(trim($email));
        $this->ensureAllowedAccount($user);

        if ($user->verifiedEmail() !== null && mb_strtolower($user->email) === $email) {
            throw new ApiException('Cet e-mail est déjà vérifié sur ton compte.', 409, 'email_already_verified');
        }
        $this->ensureAvailable($user, $email);

        return $this->sendCode($user, $email);
    }

    public function resend(User $user): array
    {
        $this->ensureAllowedAccount($user);

        if ($user->pending_email === null) {
            throw new ApiException('Aucun e-mail en attente de vérification. Saisis ton e-mail.', 400, 'no_pending_email');
        }

        return $this->sendCode($user, $user->pending_email);
    }

    public function verify(User $user, string $code): array
    {
        $this->ensureAllowedAccount($user);

        // Contrôles hors transaction : l'invalidation du code au 5e échec doit rester enregistrée
        $user->refresh();
        if ($user->pending_email === null || $user->email_code === null) {
            throw new ApiException('Aucun code en attente. Saisis ton e-mail pour recevoir un code.', 400, 'no_pending_email');
        }
        if (now()->isAfter($user->email_code_expires_at)) {
            throw new ApiException('Code expiré. Demande-en un nouveau.', 400, 'code_expired');
        }
        if (!Hash::check($code, $user->email_code)) {
            $this->failAttempt($user);
        }

        return DB::transaction(function () use ($user) {
            $email = $user->pending_email;
            $this->ensureAvailable($user, $email); // prise par un autre compte entre-temps
            $old = $user->verifiedEmail();

            $user->forceFill([
                'email' => $email, 'email_verified_at' => now(),
                'pending_email' => null, 'email_code' => null, 'email_code_expires_at' => null, 'email_code_sent_at' => null,
            ])->save();
            RateLimiter::clear($this->attemptsKey($user));

            if ($old !== null && mb_strtolower($old) !== $email) {
                $this->mailer->emailChanged($user, $old, $email);
            }

            return ['message' => 'E-mail vérifié. Tu recevras les décisions sur tes Maracanas par e-mail.', 'user' => UserPresenter::format($user)];
        });
    }

    /** Retire l'adresse (et une vérification en cours) : plus aucun e-mail envoyé */
    public function remove(User $user): array
    {
        $this->ensureAllowedAccount($user);

        $user->forceFill([
            'email' => null, 'email_verified_at' => null,
            'pending_email' => null, 'email_code' => null, 'email_code_expires_at' => null, 'email_code_sent_at' => null,
        ])->save();

        return ['message' => 'E-mail retiré. Tu ne recevras plus d\'e-mails de Top Maracana.', 'user' => UserPresenter::format($user)];
    }

    // ── Outils ────────────────────────────────────────────────

    private function sendCode(User $user, string $email): array
    {
        if ($user->email_code_sent_at !== null) {
            $wait = self::RESEND_AFTER_SECONDS - (int) floor($user->email_code_sent_at->diffInSeconds(now()));
            if ($wait > 0) {
                throw new ApiException("Patiente $wait secondes avant de demander un nouveau code.", 429, 'too_many_requests', ['retry_after' => $wait]);
            }
        }

        // 5 codes par jour et par compte, et 5 par adresse (on n'inonde pas la boîte de quelqu'un d'autre)
        foreach (["email-code:user:{$user->id}", 'email-code:to:' . sha1($email)] as $key) {
            if (RateLimiter::tooManyAttempts($key, self::MAX_CODES_PER_DAY)) {
                throw new ApiException('Nombre maximum de codes atteint pour aujourd\'hui. Réessaie demain.', 429, 'email_limit_reached', ['retry_after' => RateLimiter::availableIn($key)]);
            }
        }
        RateLimiter::hit("email-code:user:{$user->id}", 86400);
        RateLimiter::hit('email-code:to:' . sha1($email), 86400);

        $code = SmsCodeService::generateCode();
        $user->forceFill([
            'pending_email'         => $email,
            'email_code'            => Hash::make($code),
            'email_code_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            'email_code_sent_at'    => now(),
        ])->save();
        RateLimiter::clear($this->attemptsKey($user));

        $this->mailer->code($user, $email, $code, self::CODE_TTL_MINUTES);

        return [
            'message'      => "Code envoyé à $email. Il marche pendant " . self::CODE_TTL_MINUTES . ' minutes.',
            'pending_email'=> $email,
            'expires_in'   => self::CODE_TTL_MINUTES * 60,
            'resend_after' => self::RESEND_AFTER_SECONDS,
        ];
    }

    /** Ni l'adresse d'un autre compte, ni celle de l'administrateur principal */
    private function ensureAvailable(User $user, string $email): void
    {
        $taken = User::whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->id)->exists()
            || $email === User::principalAdminEmail();

        if ($taken) {
            throw new ApiException('Cet e-mail est déjà utilisé par un autre compte.', 409, 'email_taken');
        }
    }

    /** Les admins gèrent leur e-mail (identifiant de connexion) depuis le tableau de bord */
    private function ensureAllowedAccount(User $user): void
    {
        if ($user->isAdmin()) {
            throw new ApiException('Un compte administrateur ne change pas son e-mail depuis l\'app.', 403, 'forbidden');
        }
    }

    private function attemptsKey(User $user): string
    {
        return "email-code-failures:{$user->id}";
    }

    /** Code incorrect : au 5e échec, le code est invalidé et il faut en demander un nouveau */
    private function failAttempt(User $user): never
    {
        $failures = RateLimiter::hit($this->attemptsKey($user), self::CODE_TTL_MINUTES * 60);

        if ($failures >= self::MAX_ATTEMPTS) {
            $user->forceFill(['email_code' => null, 'email_code_expires_at' => null])->save();
            RateLimiter::clear($this->attemptsKey($user));

            throw new ApiException('Trop de codes incorrects : ce code a été invalidé. Demande-en un nouveau.', 400, 'code_invalidated');
        }

        $remaining = self::MAX_ATTEMPTS - $failures;
        throw new ApiException("Code incorrect. Il te reste $remaining essai(s).", 400, 'invalid_code', ['attempts_left' => $remaining]);
    }
}
