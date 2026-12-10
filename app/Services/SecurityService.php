<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Http\Middleware\EnsureAccountNotBlocked;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\PhoneNumber;
use App\Support\UserPresenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Code secret (connexion et confirmation des actions sensibles), sessions et
 * appareils de confiance. Code secret, codes SMS et jetons d'appareil ne sont stockés que hashés.
 */
class SecurityService
{
    public function __construct(
        private SmsCodeService $sms
    ) {
    }

    /** Mauvais codes secrets avant blocage (connexion, changement de code et confirmation confondus) */
    public const MAX_PIN_ATTEMPTS = 5;
    public const PIN_LOCK_SECONDS = 900;

    /** Mauvais codes SMS avant invalidation du code */
    private const MAX_CODE_ATTEMPTS = 5;

    // ── Session ───────────────────────────────────────────────

    /**
     * Réponse de connexion. Le jeton du téléphone est émis (nouvel appareil) ou renouvelé
     * à chaque session : l'app doit enregistrer celui reçu.
     */
    public function startSession(User $user, ?UserDevice $device, ?string $deviceName, string $message = 'Connexion réussie.'): array
    {
        if ($user->isBlocked()) {
            throw EnsureAccountNotBlocked::exception($user);
        }

        $token = Str::random(64);

        if ($device) {
            $device->update(['token_hash' => UserDevice::hashToken($token), 'last_used_at' => now()] + ($deviceName ? ['name' => $deviceName] : []));
        } else {
            $device = $user->devices()->create(['name' => $deviceName ?: 'Téléphone', 'token_hash' => UserDevice::hashToken($token), 'last_used_at' => now()]);
        }

        return [
            'message'      => $message,
            'access_token' => JWTAuth::fromUser($user),
            'token_type'   => 'Bearer',
            'expires_in'   => config('jwt.ttl') * 60,
            'user'         => UserPresenter::format($user->fresh()),
            'device_token' => $token,
            'device_id'    => $device->id,
        ];
    }

    // ── Code secret ───────────────────────────────────────────

    /**
     * Vérifie un code secret avec le compteur d'erreurs et le blocage.
     *
     * @return array{0: string, 1: array}|null null si le code est bon, sinon [code d'erreur, champs en plus]
     */
    public function verifyPin(User $user, string $pin): ?array
    {
        return DB::transaction(function () use ($user, $pin) {
            $user = User::whereKey($user->id)->lockForUpdate()->first();

            if (!$user->hasPin()) {
                return ['pin_not_set', []];
            }
            if ($user->pin_locked_until?->isFuture()) {
                return ['pin_locked', ['retry_after' => (int) ceil(now()->diffInSeconds($user->pin_locked_until))]];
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
                return ['pin_locked', ['retry_after' => self::PIN_LOCK_SECONDS]];
            }

            $user->forceFill(['pin_failed_attempts' => $attempts])->save();

            return ['invalid_pin', ['attempts_left' => self::MAX_PIN_ATTEMPTS - $attempts]];
        });
    }

    /** Erreur d'un mauvais code secret ; $invalidStatus : 401 à la connexion, 403 ailleurs */
    public function pinException(array $failure, int $invalidStatus): ApiException
    {
        [$code, $extra] = $failure;

        return match ($code) {
            'pin_locked'  => new ApiException('Trop d\'essais. Code bloqué.', 423, $code, $extra),
            'invalid_pin' => new ApiException('Code secret incorrect.', $invalidStatus, $code, $extra),
            default       => new ApiException('Aucun code secret sur ce compte : utilisez « code secret oublié ».', 403, $code),
        };
    }

    /**
     * Confirmation d'une action sensible (X-Confirm-Pin).
     *
     * @return array{0: int, 1: array}|null null si le code est bon, sinon [statut HTTP, corps de l'erreur]
     */
    public function checkPin(User $user, string $pin): ?array
    {
        $failure = $this->verifyPin($user, $pin);
        if ($failure === null) {
            return null;
        }

        $e = $this->pinException($failure, 403);

        return [$e->status(), ['code' => $e->errorCode, 'message' => $e->getMessage(), ...$e->extra]];
    }

    /** Changer son code secret (connecté) : code actuel exigé */
    public function changePin(User $user, string $currentPin, string $pin): array
    {
        if ($failure = $this->verifyPin($user, $currentPin)) {
            throw $this->pinException($failure, 403);
        }
        if ($currentPin === $pin) {
            throw ValidationException::withMessages(['pin' => 'Le nouveau code secret doit être différent de l\'actuel.']);
        }

        $this->storePin($user, $pin);

        return ['message' => 'Code secret modifié.', 'user' => UserPresenter::format($user->fresh())];
    }

    /** Nouveau code secret : compteur, blocage et « à changer » remis à zéro */
    public function storePin(User $user, string $pin): void
    {
        $user->forceFill([
            'pin_hash'            => Hash::make($pin),
            'pin_failed_attempts' => 0,
            'pin_locked_until'    => null,
            'must_change_pin'     => false,
        ])->save();
    }

    public function forgotPin(User $user): array
    {
        // Ancien compte sans numéro (session ouverte avant le passage au téléphone)
        if (!$user->phone) {
            throw new ApiException('Aucun numéro de téléphone sur ce compte : impossible d\'envoyer un code.', 422, 'phone_missing');
        }

        $this->sms->send($user->phone, 'pin_reset', function (string $code) use ($user) {
            $user->forceFill(['pin_reset_code' => Hash::make($code), 'pin_reset_expires_at' => now()->addMinutes(SmsCodeService::ttlMinutes())])->save();
            RateLimiter::clear($this->codeFailuresKey($user));
        }, $user->id);

        return ['message' => 'Un code de vérification a été envoyé au ' . PhoneNumber::mask($user->phone)];
    }

    /** Code reçu par SMS (connecté) → nouveau code secret, compteur d'erreurs et blocage remis à zéro */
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
            $failures = RateLimiter::hit($this->codeFailuresKey($user), SmsCodeService::ttlMinutes() * 60);
            if ($failures >= self::MAX_CODE_ATTEMPTS) {
                $user->forceFill(['pin_reset_code' => null, 'pin_reset_expires_at' => null])->save();
                RateLimiter::clear($this->codeFailuresKey($user));
                throw ValidationException::withMessages(['code' => 'Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.']);
            }
            throw ValidationException::withMessages(['code' => 'Code incorrect. Il vous reste ' . (self::MAX_CODE_ATTEMPTS - $failures) . ' essai(s).']);
        }

        $this->storePin($user, $pin);
        $user->forceFill(['pin_reset_code' => null, 'pin_reset_expires_at' => null])->save();
        RateLimiter::clear($this->codeFailuresKey($user));

        return ['message' => 'Code secret réinitialisé.', 'has_pin' => true];
    }

    // ── Appareils et empreinte ────────────────────────────────

    /** Connexion par empreinte : seulement sur un appareil où elle est activée ; même réponse que /auth/login */
    public function biometricLogin(string $token): array
    {
        $device = UserDevice::findActive($token);
        if (!$device?->hasBiometric()) {
            throw new ApiException('Empreinte non activée sur ce téléphone : connectez-vous avec votre code secret.', 401, 'device_invalid');
        }

        return $this->startSession($device->user, $device, null);
    }

    /** Appareil actif appartenant à cet utilisateur (null sinon) */
    public function ownedDevice(User $user, ?string $token): ?UserDevice
    {
        $device = UserDevice::findActive($token);

        return $device && $device->user_id === $user->id ? $device : null;
    }

    /** Appareil de cet utilisateur dont l'empreinte est activée (confirmation des actions par X-Device-Token) */
    public function biometricDevice(User $user, ?string $token): ?UserDevice
    {
        $device = $this->ownedDevice($user, $token);

        return $device?->hasBiometric() ? $device : null;
    }

    /**
     * Active l'empreinte (code secret déjà vérifié par l'appelant) sur l'appareil du device_token
     * s'il appartient au compte, sinon sur un nouvel appareil. Le jeton est renouvelé : l'app garde celui reçu.
     */
    public function enableBiometric(User $user, ?string $deviceToken, string $deviceName): array
    {
        $token = Str::random(64);
        $attributes = ['token_hash' => UserDevice::hashToken($token), 'biometric_enabled_at' => now(), 'last_used_at' => now(), 'name' => $deviceName];

        if ($device = $this->ownedDevice($user, $deviceToken)) {
            $device->update($attributes);
        } else {
            $device = $user->devices()->create($attributes);
        }

        return ['message' => 'Empreinte activée sur ce téléphone.', 'device_token' => $token, 'device_id' => $device->id];
    }

    /** Retire l'empreinte de cet appareil ; sans effet pour un jeton inconnu ou d'un autre compte */
    public function disableBiometric(User $user, ?string $deviceToken): void
    {
        $this->ownedDevice($user, $deviceToken)?->update(['biometric_enabled_at' => null]);
    }

    public function revokeDevice(User $user, ?string $token): array
    {
        $device = $this->ownedDevice($user, $token)
            ?? throw new ApiException('Appareil non reconnu.', 403, 'device_invalid');

        $device->update(['revoked_at' => now()]);

        return ['message' => 'Appareil oublié : l\'empreinte n\'y fonctionne plus.'];
    }

    public static function revokeAllDevices(User $user): void
    {
        $user->devices()->active()->update(['revoked_at' => now()]);
    }

    private function codeFailuresKey(User $user): string
    {
        return "code-failures:pin:{$user->id}";
    }
}
