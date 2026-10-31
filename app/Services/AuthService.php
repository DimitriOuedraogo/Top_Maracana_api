<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Mail\DeviceCodeMail;
use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\User;
use App\Repositories\AuthRepository;
use App\Support\UserPresenter;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Connexion par e-mail + code secret à 4 chiffres (plus de mot de passe).
 * Un téléphone inconnu est vérifié une fois par un code envoyé par e-mail.
 */
class AuthService
{
    /** Nombre de codes e-mail incorrects tolérés avant l'invalidation du code (contre la force brute). */
    private const MAX_CODE_ATTEMPTS = 5;

    /** Délai minimum entre deux envois du code « nouveau téléphone » */
    private const DEVICE_CODE_RESEND_SECONDS = 60;

    public function __construct(
        protected AuthRepository $authRepository,
        protected SecurityService $security
    ) {}

    // ── Compteur d'erreurs des codes e-mail ───────────────────

    private function codeFailuresKey(User $user, string $purpose): string
    {
        return "code-failures:$purpose:{$user->id}";
    }

    /** Nouveau code envoyé ou code accepté : le compteur d'erreurs repart de zéro. */
    private function resetCodeFailures(User $user, string $purpose): void
    {
        RateLimiter::clear($this->codeFailuresKey($user, $purpose));
    }

    /** Code incorrect : au 5e échec, le code est invalidé et il faut en demander un nouveau. */
    private function failCodeAttempt(User $user, string $purpose): never
    {
        $failures = RateLimiter::hit($this->codeFailuresKey($user, $purpose), 600);

        if ($failures >= self::MAX_CODE_ATTEMPTS) {
            $user->forceFill(match ($purpose) {
                'email'  => ['email_verification_code' => null, 'email_verification_expires_at' => null],
                'device' => ['device_code' => null, 'device_code_expires_at' => null],
                default  => ['password_reset_code' => null, 'password_reset_expires_at' => null],
            })->save();
            $this->resetCodeFailures($user, $purpose);

            throw new ApiException('Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.', 400, 'code_invalidated');
        }

        $remaining = self::MAX_CODE_ATTEMPTS - $failures;
        throw new ApiException("Code incorrect. Il vous reste $remaining essai(s).", 400, 'invalid_code', ['attempts_left' => $remaining]);
    }

    private function checkResetCode(?User $user, string $code): void
    {
        if (!$user) {
            throw new ApiException('Code incorrect.', 400, 'invalid_code');
        }

        if ($user->password_reset_code === null) {
            throw new ApiException('Aucun code valide. Veuillez refaire une demande.', 400, 'no_pending_code');
        }

        if (!hash_equals($user->password_reset_code, $code)) {
            $this->failCodeAttempt($user, 'reset');
        }

        if (now()->isAfter($user->password_reset_expires_at)) {
            throw new ApiException('Code expiré. Veuillez refaire une demande.', 400, 'code_expired');
        }
    }

    private function sendVerificationCode(User $user): void
    {
        $code = SecurityService::generateCode();
        $this->authRepository->setEmailVerificationCode($user, $code);
        $this->resetCodeFailures($user, 'email');
        SecurityService::sendCode($user, new VerifyEmailMail($user, $code), 'vérification de l\'e-mail', $code);
    }

    // ── Inscription et vérification de l'e-mail ───────────────

    public function register(array $data): array
    {
        $user = $this->authRepository->create($data);
        $this->sendVerificationCode($user);

        return [
            'message' => 'Inscription réussie. Un code de vérification a été envoyé à ' . $user->email,
            'user'    => UserPresenter::format($user),
        ];
    }

    /** Code reçu par e-mail → connecté directement, ce téléphone devient reconnu */
    public function verifyEmail(string $email, string $code, string $deviceName): array
    {
        $user = $this->authRepository->findByEmail($email)
            ?? throw new ApiException('Aucun compte associé à cet email.', 404, 'account_not_found');

        if ($user->email_verified_at) {
            throw new ApiException('Email déjà vérifié. Connectez-vous avec votre code secret.', 400, 'already_verified');
        }

        if ($user->email_verification_code === null) {
            throw new ApiException('Aucun code valide. Demandez un nouveau code.', 400, 'no_pending_code');
        }

        if (!hash_equals($user->email_verification_code, $code)) {
            $this->failCodeAttempt($user, 'email');
        }

        if (now()->isAfter($user->email_verification_expires_at)) {
            throw new ApiException('Code expiré. Veuillez en demander un nouveau.', 400, 'code_expired');
        }

        $this->authRepository->markEmailAsVerified($user);
        $this->resetCodeFailures($user, 'email');

        return $this->security->startSession($user, null, $deviceName, 'Email vérifié avec succès.');
    }

    public function resendVerificationCode(string $email): array
    {
        $user = $this->authRepository->findByEmail($email)
            ?? throw new ApiException('Aucun compte associé à cet email.', 404, 'account_not_found');

        if ($user->email_verified_at) {
            throw new ApiException('Cet email est déjà vérifié.', 400, 'already_verified');
        }

        $this->sendVerificationCode($user);

        return ['message' => 'Un nouveau code a été envoyé à ' . $email];
    }

    // ── Connexion ─────────────────────────────────────────────

    /**
     * E-mail + code secret. Téléphone connu (device_token valide pour ce compte) → session ;
     * sinon un code est envoyé par e-mail pour vérifier ce téléphone (verify-device).
     */
    public function login(array $data): array
    {
        $user = $this->authRepository->findByEmail($data['email']);
        if (!$user) {
            $this->logLocal($data['email'], 'compte inconnu (401 invalid_credentials), aucun code envoyé');
            throw new ApiException('Email ou code secret incorrect.', 401, 'invalid_credentials');
        }

        if ($failure = $this->security->verifyPin($user, (string) $data['pin'])) {
            $e = $this->security->pinException($failure, 401);
            $this->logLocal($user->email, "code secret refusé ({$e->status()} {$e->errorCode}), aucun code nouveau téléphone envoyé");
            throw $e;
        }

        if (!$user->email_verified_at) {
            $this->sendVerificationCode($user);
            throw new ApiException('Email non vérifié. Un nouveau code a été envoyé à ' . $user->email, 403, 'email_not_verified');
        }

        if ($device = $this->security->ownedDevice($user, $data['device_token'] ?? null)) {
            return $this->security->startSession($user, $device, $data['device_name'] ?? null);
        }

        // Pas de nouvel envoi si un code vient de partir (l'app peut relancer la connexion)
        if ($this->deviceCodeRecentlySent($user)) {
            $this->logLocal($user->email, "code nouveau téléphone déjà envoyé à {$user->device_code_sent_at} (moins de " . self::DEVICE_CODE_RESEND_SECONDS . ' s), pas de nouvel envoi');
        } else {
            $this->sendDeviceCode($user);
        }

        throw new ApiException('Nouveau téléphone : un code a été envoyé à ' . $user->email, 403, 'device_verification_required');
    }

    /** Code « nouveau téléphone » → session avec un nouveau device_token */
    public function verifyDevice(string $email, string $code, string $deviceName): array
    {
        $user = $this->authRepository->findByEmail($email)
            ?? throw new ApiException('Code incorrect.', 400, 'invalid_code');

        if ($user->device_code === null) {
            throw new ApiException('Aucun code valide. Reconnectez-vous avec votre code secret.', 400, 'no_pending_code');
        }

        if (!Hash::check($code, $user->device_code)) {
            $this->failCodeAttempt($user, 'device');
        }

        if (now()->isAfter($user->device_code_expires_at)) {
            throw new ApiException('Code expiré. Reconnectez-vous avec votre code secret pour en recevoir un nouveau.', 400, 'code_expired');
        }

        $user->forceFill(['device_code' => null, 'device_code_expires_at' => null])->save();
        $this->resetCodeFailures($user, 'device');

        return $this->security->startSession($user, null, $deviceName, 'Téléphone vérifié.');
    }

    /** Renvoi du code « nouveau téléphone », seulement s'il a été demandé par un bon code secret */
    public function resendDeviceCode(string $email): array
    {
        $user = $this->authRepository->findByEmail($email);

        if (!$user || $user->device_code === null) {
            throw new ApiException('Aucun code en attente : reconnectez-vous avec votre code secret.', 400, 'no_pending_code');
        }

        if ($this->deviceCodeRecentlySent($user)) {
            $retryAfter = self::DEVICE_CODE_RESEND_SECONDS - (int) $user->device_code_sent_at->diffInSeconds(now());
            throw new ApiException("Patientez $retryAfter secondes avant de demander un nouveau code.", 429, 'too_many_requests', ['retry_after' => max(1, $retryAfter)]);
        }

        $this->sendDeviceCode($user);

        return ['message' => 'Un nouveau code a été envoyé à ' . $user->email];
    }

    /** En local : pourquoi la connexion n'a pas envoyé de code (diagnostic depuis le téléphone) */
    private function logLocal(string $email, string $reason): void
    {
        if (app()->isLocal()) {
            Log::info("Connexion de $email : $reason");
        }
    }

    private function deviceCodeRecentlySent(User $user): bool
    {
        return $user->device_code !== null && $user->device_code_sent_at?->gt(now()->subSeconds(self::DEVICE_CODE_RESEND_SECONDS));
    }

    private function sendDeviceCode(User $user): void
    {
        $code = SecurityService::generateCode();
        $user->forceFill([
            'device_code'            => Hash::make($code),
            'device_code_expires_at' => now()->addMinutes(10),
            'device_code_sent_at'    => now(),
        ])->save();
        $this->resetCodeFailures($user, 'device');

        SecurityService::sendCode($user, new DeviceCodeMail($user, $code), 'nouveau téléphone', $code);
    }

    public function logout(): array
    {
        // Le téléphone déconnecté ne doit plus recevoir les push de ce compte
        auth('api')->user()?->update(['fcm_token' => null]);

        JWTAuth::invalidate(JWTAuth::getToken());

        return ['message' => 'Déconnexion réussie.'];
    }

    public function refreshToken(): array
    {
        $newToken = JWTAuth::refresh(JWTAuth::getToken());

        return [
            'access_token' => $newToken,
            'token_type'   => 'Bearer',
            'expires_in'   => config('jwt.ttl') * 60,
        ];
    }

    // ── Code secret oublié (non connecté) ─────────────────────

    public function forgotPassword(string $email): array
    {
        $user = $this->authRepository->findByEmail($email);

        // Toujours retourner le même message pour des raisons de sécurité
        if (!$user) {
            return ['message' => 'Si cet email existe, un code a été envoyé.'];
        }

        $code = SecurityService::generateCode();
        $this->authRepository->setPasswordResetCode($user, $code);
        $this->resetCodeFailures($user, 'reset');
        SecurityService::sendCode($user, new ResetPasswordMail($user, $code), 'code secret oublié', $code);

        return ['message' => 'Un code de réinitialisation a été envoyé à ' . $email];
    }

    /** Vérifier le code de réinitialisation (étape intermédiaire) */
    public function verifyResetCode(string $email, string $code): array
    {
        $this->checkResetCode($this->authRepository->findByEmail($email), $code);

        return ['message' => 'Code valide. Vous pouvez maintenant choisir un nouveau code secret.'];
    }

    /**
     * Nouveau code secret : compte débloqué, autres téléphones révoqués,
     * ce téléphone devient reconnu → session.
     */
    public function resetPassword(array $data): array
    {
        $user = $this->authRepository->findByEmail($data['email']);
        $this->checkResetCode($user, $data['code']);

        $this->security->storePin($user, (string) $data['pin']);
        $user->forceFill(['password_reset_code' => null, 'password_reset_expires_at' => null])->save();
        $this->resetCodeFailures($user, 'reset');
        SecurityService::revokeAllDevices($user);

        return $this->security->startSession($user, null, $data['device_name'], 'Code secret réinitialisé.');
    }

    public function me(): array
    {
        return UserPresenter::format(JWTAuth::parseToken()->authenticate());
    }
}
