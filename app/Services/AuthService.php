<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Http\Middleware\EnsureAccountNotBlocked;
use App\Models\User;
use App\Repositories\AuthRepository;
use App\Support\PhoneNumber;
use App\Support\UserPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Connexion par numéro de téléphone + code secret à 4 chiffres.
 * Les codes à 6 chiffres partent par SMS (payants) : seulement quand ils sont indispensables.
 */
class AuthService
{
    /** Nombre de codes incorrects tolérés avant l'invalidation du code (contre la force brute). */
    private const MAX_CODE_ATTEMPTS = 5;

    public function __construct(
        protected AuthRepository $authRepository,
        protected SecurityService $security,
        protected SmsCodeService $sms
    ) {}

    // ── Compteur d'erreurs des codes SMS ──────────────────────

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
        $failures = RateLimiter::hit($this->codeFailuresKey($user, $purpose), SmsCodeService::ttlMinutes() * 60);

        if ($failures >= self::MAX_CODE_ATTEMPTS) {
            $user->forceFill(match ($purpose) {
                'phone'  => ['phone_verification_code' => null, 'phone_verification_expires_at' => null],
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

        if (!Hash::check($code, $user->password_reset_code)) {
            $this->failCodeAttempt($user, 'reset');
        }

        if (now()->isAfter($user->password_reset_expires_at)) {
            throw new ApiException('Code expiré. Veuillez refaire une demande.', 400, 'code_expired');
        }
    }

    private function sendVerificationCode(User $user): void
    {
        $this->sms->send($user->phone, 'verification', function (string $code) use ($user) {
            $user->forceFill([
                'phone_verification_code'       => Hash::make($code),
                'phone_verification_expires_at' => now()->addMinutes(SmsCodeService::ttlMinutes()),
            ])->save();
            $this->resetCodeFailures($user, 'phone');
        }, $user->id);
    }

    private function sentTo(User|string $phone): string
    {
        return PhoneNumber::mask($phone instanceof User ? $phone->phone : $phone);
    }

    // ── Inscription et vérification du numéro ────────────────

    /** Un seul SMS, une fois toutes les données validées ; rien n'est créé si le SMS est refusé (limites). */
    public function register(array $data): array
    {
        $user = DB::transaction(function () use ($data) {
            $user = $this->authRepository->create($data);
            $this->sendVerificationCode($user);

            return $user;
        });

        return [
            'message' => 'Inscription réussie. Un code a été envoyé au ' . $this->sentTo($user),
            'user'    => UserPresenter::format($user->fresh()),
        ];
    }

    /** Code reçu par SMS → connecté directement, ce téléphone devient reconnu */
    public function verifyPhone(string $phone, string $code, string $deviceName): array
    {
        $user = $this->authRepository->findByPhone($phone)
            ?? throw new ApiException('Aucun compte associé à ce numéro.', 404, 'account_not_found');

        if ($user->phone_verified_at) {
            throw new ApiException('Numéro déjà vérifié. Connectez-vous avec votre code secret.', 400, 'already_verified');
        }

        if ($user->phone_verification_code === null) {
            throw new ApiException('Aucun code valide. Demandez un nouveau code.', 400, 'no_pending_code');
        }

        if (!Hash::check($code, $user->phone_verification_code)) {
            $this->failCodeAttempt($user, 'phone');
        }

        if (now()->isAfter($user->phone_verification_expires_at)) {
            throw new ApiException('Code expiré. Veuillez en demander un nouveau.', 400, 'code_expired');
        }

        $this->authRepository->markPhoneAsVerified($user);
        $this->resetCodeFailures($user, 'phone');

        return $this->security->startSession($user, null, $deviceName, 'Numéro vérifié avec succès.');
    }

    /** Seul moyen de recevoir un nouveau code de vérification : à la demande de l'utilisateur */
    public function resendVerificationCode(string $phone): array
    {
        $user = $this->authRepository->findByPhone($phone)
            ?? throw new ApiException('Aucun compte associé à ce numéro.', 404, 'account_not_found');

        if ($user->phone_verified_at) {
            throw new ApiException('Ce numéro est déjà vérifié.', 400, 'already_verified');
        }
        if ($user->isBlocked()) {
            throw EnsureAccountNotBlocked::exception($user);
        }

        $this->sendVerificationCode($user);

        return ['message' => 'Un nouveau code a été envoyé au ' . $this->sentTo($user)];
    }

    // ── Connexion ─────────────────────────────────────────────

    /**
     * Numéro + code secret. Téléphone connu (device_token valide pour ce compte) → session ;
     * sinon un SMS est envoyé pour vérifier ce téléphone (verify-device), seulement après un bon code secret.
     */
    public function login(array $data): array
    {
        $user = $this->authRepository->findByPhone($data['phone']);
        if (!$user) {
            $this->logLocal($data['phone'], 'compte inconnu (401 invalid_credentials), aucun SMS envoyé');
            throw new ApiException('Numéro ou code secret incorrect.', 401, 'invalid_credentials');
        }

        if ($failure = $this->security->verifyPin($user, (string) $data['pin'])) {
            $e = $this->security->pinException($failure, 401);
            $this->logLocal($user->phone, "code secret refusé ({$e->status()} {$e->errorCode}), aucun SMS envoyé");
            throw $e;
        }

        // Compte suspendu : refusé avant tout SMS
        if ($user->isBlocked()) {
            throw EnsureAccountNotBlocked::exception($user);
        }

        // Plus d'envoi automatique : le code se redemande par /auth/resend-verification
        if (!$user->phone_verified_at) {
            $this->logLocal($user->phone, 'numéro non vérifié (403 phone_not_verified), aucun SMS envoyé');
            throw new ApiException('Numéro non vérifié. Demandez un code pour le vérifier.', 403, 'phone_not_verified');
        }

        if ($device = $this->security->ownedDevice($user, $data['device_token'] ?? null)) {
            return $this->security->startSession($user, $device, $data['device_name'] ?? null);
        }

        // Pas de nouveau SMS si un code vient de partir (l'app peut relancer la connexion)
        if ($this->deviceCodeRecentlySent($user)) {
            $this->logLocal($user->phone, "code nouveau téléphone déjà envoyé à {$user->device_code_sent_at}, pas de nouveau SMS");
        } else {
            $this->sendDeviceCode($user);
        }

        throw new ApiException('Nouveau téléphone : un code a été envoyé au ' . $this->sentTo($user), 403, 'device_verification_required');
    }

    /** Code « nouveau téléphone » → session avec un nouveau device_token */
    public function verifyDevice(string $phone, string $code, string $deviceName): array
    {
        $user = $this->authRepository->findByPhone($phone)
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
    public function resendDeviceCode(string $phone): array
    {
        $user = $this->authRepository->findByPhone($phone);

        if (!$user || $user->device_code === null) {
            throw new ApiException('Aucun code en attente : reconnectez-vous avec votre code secret.', 400, 'no_pending_code');
        }

        $this->sendDeviceCode($user);

        return ['message' => 'Un nouveau code a été envoyé au ' . $this->sentTo($user)];
    }

    /** En local : pourquoi la connexion n'a pas envoyé de SMS (diagnostic depuis le téléphone) */
    private function logLocal(string $phone, string $reason): void
    {
        if (app()->isLocal()) {
            Log::info("Connexion de $phone : $reason");
        }
    }

    private function deviceCodeRecentlySent(User $user): bool
    {
        return $user->device_code !== null
            && $user->device_code_sent_at?->gt(now()->subSeconds(SmsCodeService::resendAfterSeconds()));
    }

    private function sendDeviceCode(User $user): void
    {
        $this->sms->send($user->phone, 'device', function (string $code) use ($user) {
            $user->forceFill([
                'device_code'            => Hash::make($code),
                'device_code_expires_at' => now()->addMinutes(SmsCodeService::ttlMinutes()),
                'device_code_sent_at'    => now(),
            ])->save();
            $this->resetCodeFailures($user, 'device');
        }, $user->id);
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

    /**
     * Même réponse et mêmes limites que le numéro ait un compte ou non (ne révèle pas l'existence d'un compte) :
     * la demande est toujours comptée, le SMS ne part que pour un compte.
     */
    public function forgotPassword(string $phone): array
    {
        // Compte suspendu : traité comme un numéro sans compte (même réponse, aucun SMS payé)
        $user = $this->authRepository->findByPhone($phone);
        $user = $user?->isBlocked() ? null : $user;

        $this->sms->send($phone, 'reset', $user ? function (string $code) use ($user) {
            $this->authRepository->setPasswordResetCode($user, Hash::make($code), SmsCodeService::ttlMinutes());
            $this->resetCodeFailures($user, 'reset');
        } : null, $user?->id);

        return ['message' => 'Si un compte existe pour le ' . $this->sentTo($phone) . ', un code lui a été envoyé par SMS.'];
    }

    /** Vérifier le code de réinitialisation (étape intermédiaire) */
    public function verifyResetCode(string $phone, string $code): array
    {
        $this->checkResetCode($this->authRepository->findByPhone($phone), $code);

        return ['message' => 'Code valide. Vous pouvez maintenant choisir un nouveau code secret.'];
    }

    /**
     * Nouveau code secret : compte débloqué, autres téléphones révoqués,
     * ce téléphone devient reconnu → session. Le code reçu par SMS prouve aussi la possession du numéro.
     */
    public function resetPassword(array $data): array
    {
        $user = $this->authRepository->findByPhone($data['phone']);
        $this->checkResetCode($user, $data['code']);

        $this->security->storePin($user, (string) $data['pin']);
        $user->forceFill([
            'password_reset_code'       => null,
            'password_reset_expires_at' => null,
            'phone_verified_at'         => $user->phone_verified_at ?? now(),
        ])->save();
        $this->resetCodeFailures($user, 'reset');
        SecurityService::revokeAllDevices($user);

        return $this->security->startSession($user, null, $data['device_name'], 'Code secret réinitialisé.');
    }

    public function me(): array
    {
        return UserPresenter::format(JWTAuth::parseToken()->authenticate());
    }
}
