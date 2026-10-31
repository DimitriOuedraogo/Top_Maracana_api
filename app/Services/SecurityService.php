<?php

namespace App\Services;

use App\Mail\ResetPinMail;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Code secret (confirmation des actions sensibles) et appareils de confiance (empreinte).
 * Le code secret, le code reçu par e-mail et les jetons d'appareil ne sont stockés que hashés.
 */
class SecurityService
{
    /** Mauvais codes secrets avant blocage */
    public const MAX_PIN_ATTEMPTS = 5;
    public const PIN_LOCK_SECONDS = 900;

    /** Mauvais codes e-mail avant invalidation du code */
    private const MAX_CODE_ATTEMPTS = 5;

    public function __construct(
        protected AuthService $authService
    ) {
    }

    // ── Code secret ───────────────────────────────────────────

    /** Crée ou remplace le code secret (mot de passe exigé) */
    public function setPin(User $user, string $pin, string $password): array
    {
        $this->checkPassword($user, $password);

        $user->forceFill(['pin_hash' => Hash::make($pin), 'pin_failed_attempts' => 0, 'pin_locked_until' => null])->save();

        return ['message' => 'Code secret enregistré.', 'has_pin' => true];
    }

    public function forgotPin(User $user): array
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $user->forceFill(['pin_reset_code' => Hash::make($code), 'pin_reset_expires_at' => now()->addMinutes(10)])->save();
        RateLimiter::clear($this->codeFailuresKey($user));

        Mail::to($user->email)->send(new ResetPinMail($user, $code));

        return ['message' => 'Un code de vérification a été envoyé à ' . $user->email];
    }

    /** Code reçu par e-mail → nouveau code secret, compteur d'erreurs et blocage remis à zéro */
    public function resetPin(User $user, string $code, string $pin): array
    {
        if ($user->pin_reset_code === null) {
            throw ValidationException::withMessages(['code' => 'Aucun code valide. Demandez-en un nouveau.']);
        }
        if (now()->isAfter($user->pin_reset_expires_at)) {
            $user->forceFill(['pin_reset_code' => null, 'pin_reset_expires_at' => null])->save();
            throw ValidationException::withMessages(['code' => 'Code expiré. Demandez-en un nouveau.']);
        }
        if (!Hash::check($code, $user->pin_reset_code)) {
            $failures = RateLimiter::hit($this->codeFailuresKey($user), 600);
            if ($failures >= self::MAX_CODE_ATTEMPTS) {
                $user->forceFill(['pin_reset_code' => null, 'pin_reset_expires_at' => null])->save();
                RateLimiter::clear($this->codeFailuresKey($user));
                throw ValidationException::withMessages(['code' => 'Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.']);
            }
            throw ValidationException::withMessages(['code' => 'Code incorrect. Il vous reste ' . (self::MAX_CODE_ATTEMPTS - $failures) . ' essai(s).']);
        }

        $user->forceFill([
            'pin_hash'             => Hash::make($pin),
            'pin_failed_attempts'  => 0,
            'pin_locked_until'     => null,
            'pin_reset_code'       => null,
            'pin_reset_expires_at' => null,
        ])->save();
        RateLimiter::clear($this->codeFailuresKey($user));

        return ['message' => 'Code secret réinitialisé.', 'has_pin' => true];
    }

    /**
     * Vérifie le code secret envoyé dans X-Confirm-Pin.
     *
     * @return array{0: int, 1: array}|null null si le code est bon, sinon [statut HTTP, corps de l'erreur]
     */
    public function checkPin(User $user, string $pin): ?array
    {
        return DB::transaction(function () use ($user, $pin) {
            $user = User::whereKey($user->id)->lockForUpdate()->first();

            if (!$user->hasPin()) {
                return [403, ['code' => 'pin_not_set', 'message' => 'Créez d\'abord votre code secret.']];
            }
            if ($user->pin_locked_until?->isFuture()) {
                return [423, $this->lockedBody((int) ceil(now()->diffInSeconds($user->pin_locked_until)))];
            }

            if (preg_match('/^\d{4}$/', $pin) && Hash::check($pin, $user->pin_hash)) {
                if ($user->pin_failed_attempts > 0 || $user->pin_locked_until !== null) {
                    $user->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => null])->save();
                }
                return null;
            }

            $attempts = $user->pin_failed_attempts + 1;
            if ($attempts >= self::MAX_PIN_ATTEMPTS) {
                $user->forceFill(['pin_failed_attempts' => 0, 'pin_locked_until' => now()->addSeconds(self::PIN_LOCK_SECONDS)])->save();
                return [423, $this->lockedBody(self::PIN_LOCK_SECONDS)];
            }

            $user->forceFill(['pin_failed_attempts' => $attempts])->save();

            return [403, ['code' => 'invalid_pin', 'message' => 'Code secret incorrect.', 'attempts_left' => self::MAX_PIN_ATTEMPTS - $attempts]];
        });
    }

    // ── Appareils de confiance ────────────────────────────────

    public function registerDevice(User $user, string $password, string $name): array
    {
        $this->checkPassword($user, $password);

        $token = Str::random(64);
        $device = $user->devices()->create(['name' => $name, 'token_hash' => UserDevice::hashToken($token)]);

        return ['message' => 'Appareil enregistré.', 'device_token' => $token, 'device_id' => $device->id];
    }

    /** Connexion par empreinte : même réponse que /auth/login */
    public function biometricLogin(string $token): array
    {
        $device = UserDevice::findActive($token)
            ?? throw new \Exception('Appareil non reconnu : connectez-vous avec votre mot de passe.', 401);

        $device->update(['last_used_at' => now()]);

        return $this->authService->issueToken($device->user);
    }

    /** Appareil actif appartenant à cet utilisateur (null sinon) */
    public function ownedDevice(User $user, ?string $token): ?UserDevice
    {
        $device = UserDevice::findActive($token);

        return $device && $device->user_id === $user->id ? $device : null;
    }

    public function revokeDevice(User $user, ?string $token): array
    {
        $device = $this->ownedDevice($user, $token)
            ?? throw new \Exception('Appareil non reconnu.', 403);

        $device->update(['revoked_at' => now()]);

        return ['message' => 'Appareil révoqué : la connexion par empreinte est désactivée sur ce téléphone.'];
    }

    public static function revokeAllDevices(User $user): void
    {
        $user->devices()->active()->update(['revoked_at' => now()]);
    }

    // ── Outils ────────────────────────────────────────────────

    private function checkPassword(User $user, string $password): void
    {
        if (!Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'Mot de passe incorrect.']);
        }
    }

    private function lockedBody(int $retryAfter): array
    {
        return ['code' => 'pin_locked', 'message' => 'Trop d\'essais. Code bloqué.', 'retry_after' => $retryAfter];
    }

    private function codeFailuresKey(User $user): string
    {
        return "code-failures:pin:{$user->id}";
    }
}
