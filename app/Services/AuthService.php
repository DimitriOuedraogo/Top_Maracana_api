<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\AuthRepository;
use App\Mail\VerifyEmailMail;
use App\Mail\ResetPasswordMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthService
{
    public function __construct(
        protected AuthRepository $authRepository
    ) {}

    /**
     * Générer un code OTP à 6 chiffres
     */
    private function generateOTP(): string
    {
        return str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** Nombre de codes incorrects tolérés avant l'invalidation du code (contre la force brute). */
    private const MAX_CODE_ATTEMPTS = 5;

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
            $user->update($purpose === 'email'
                ? ['email_verification_code' => null, 'email_verification_expires_at' => null]
                : ['password_reset_code' => null, 'password_reset_expires_at' => null]);
            $this->resetCodeFailures($user, $purpose);

            throw new \Exception('Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.', 400);
        }

        $remaining = self::MAX_CODE_ATTEMPTS - $failures;
        throw new \Exception("Code incorrect. Il vous reste $remaining essai(s).", 400);
    }

    private function checkResetCode(?User $user, string $code): void
    {
        if (!$user) {
            throw new \Exception('Code incorrect.', 400);
        }

        if ($user->password_reset_code === null) {
            throw new \Exception('Aucun code valide. Veuillez refaire une demande.', 400);
        }

        if (!hash_equals($user->password_reset_code, $code)) {
            $this->failCodeAttempt($user, 'reset');
        }

        if (now()->isAfter($user->password_reset_expires_at)) {
            throw new \Exception('Code expiré. Veuillez refaire une demande.', 400);
        }
    }

    /**
     * Inscription d'un nouvel utilisateur
     */
    public function register(array $data): array
    {
        // Créer l'utilisateur
        $user = $this->authRepository->create($data);

        // Générer OTP et l'envoyer par email
        $code = $this->generateOTP();
        $this->authRepository->setEmailVerificationCode($user, $code);
        $this->resetCodeFailures($user, 'email');
        Mail::to($user->email)->send(new VerifyEmailMail($user, $code));

        return [
            'message' => 'Inscription réussie. Un code de vérification a été envoyé à ' . $user->email,
            'user'    => $this->formatUser($user),
        ];
    }

    /**
     * Connexion
     */
    public function login(array $credentials): array
    {
        $user = $this->authRepository->findByEmail($credentials['email']);

        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            throw new \Exception('Email ou mot de passe incorrect.', 401);
        }

        if (!$user->email_verified_at) {
            // Renvoyer un nouveau code automatiquement
            $code = $this->generateOTP();
            $this->authRepository->setEmailVerificationCode($user, $code);
        $this->resetCodeFailures($user, 'email');
            Mail::to($user->email)->send(new VerifyEmailMail($user, $code));

            throw new \Exception('Email non vérifié. Un nouveau code a été envoyé à ' . $user->email, 403);
        }

        return $this->issueToken($user);
    }

    /** Réponse de connexion (mot de passe ou empreinte) */
    public function issueToken(User $user): array
    {
        return [
            'message'      => 'Connexion réussie.',
            'access_token' => JWTAuth::fromUser($user),
            'token_type'   => 'Bearer',
            'expires_in'   => config('jwt.ttl') * 60,
            'user'         => $this->formatUser($user),
        ];
    }

    /**
     * Déconnexion
     */
    public function logout(): array
    {
        // Le téléphone déconnecté ne doit plus recevoir les push de ce compte
        auth('api')->user()?->update(['fcm_token' => null]);

        JWTAuth::invalidate(JWTAuth::getToken());

        return ['message' => 'Déconnexion réussie.'];
    }

    /**
     * Rafraîchir le token JWT
     */
    public function refreshToken(): array
    {
        $newToken = JWTAuth::refresh(JWTAuth::getToken());

        return [
            'access_token' => $newToken,
            'token_type'   => 'Bearer',
            'expires_in'   => config('jwt.ttl') * 60,
        ];
    }

    /**
     * Vérifier l'email avec le code OTP
     */
    public function verifyEmail(string $email, string $code): array
    {
        $user = $this->authRepository->findByEmail($email);

        if (!$user) {
            throw new \Exception('Aucun compte associé à cet email.', 404);
        }

        if ($user->email_verified_at) {
            return ['message' => 'Email déjà vérifié. Vous pouvez vous connecter.'];
        }

        if ($user->email_verification_code === null) {
            throw new \Exception('Aucun code valide. Demandez un nouveau code.', 400);
        }

        if (!hash_equals($user->email_verification_code, $code)) {
            $this->failCodeAttempt($user, 'email');
        }

        if (now()->isAfter($user->email_verification_expires_at)) {
            throw new \Exception('Code expiré. Veuillez en demander un nouveau.', 400);
        }

        $this->authRepository->markEmailAsVerified($user);
        $this->resetCodeFailures($user, 'email');

        return ['message' => 'Email vérifié avec succès. Vous pouvez maintenant vous connecter.'];
    }

    /**
     * Renvoyer le code OTP de vérification
     */
    public function resendVerificationCode(string $email): array
    {
        $user = $this->authRepository->findByEmail($email);

        if (!$user) {
            throw new \Exception('Aucun compte associé à cet email.', 404);
        }

        if ($user->email_verified_at) {
            throw new \Exception('Cet email est déjà vérifié.', 400);
        }

        $code = $this->generateOTP();
        $this->authRepository->setEmailVerificationCode($user, $code);
        $this->resetCodeFailures($user, 'email');
        Mail::to($user->email)->send(new VerifyEmailMail($user, $code));

        return ['message' => 'Un nouveau code a été envoyé à ' . $email];
    }

    /**
     * Demander la réinitialisation du mot de passe
     */
    public function forgotPassword(string $email): array
    {
        $user = $this->authRepository->findByEmail($email);

        // Toujours retourner le même message pour des raisons de sécurité
        if (!$user) {
            return ['message' => 'Si cet email existe, un code a été envoyé.'];
        }

        $code = $this->generateOTP();
        $this->authRepository->setPasswordResetCode($user, $code);
        $this->resetCodeFailures($user, 'reset');
        Mail::to($user->email)->send(new ResetPasswordMail($user, $code));

        return ['message' => 'Un code de réinitialisation a été envoyé à ' . $email];
    }

    /**
     * Vérifier le code OTP de reset password (étape intermédiaire)
     */
    public function verifyResetCode(string $email, string $code): array
    {
        $this->checkResetCode($this->authRepository->findByEmail($email), $code);

        return ['message' => 'Code valide. Vous pouvez maintenant choisir un nouveau mot de passe.'];
    }

    /**
     * Réinitialiser le mot de passe
     */
    public function resetPassword(array $data): array
    {
        $user = $this->authRepository->findByEmail($data['email']);
        $this->checkResetCode($user, $data['code']);

        $this->authRepository->resetPassword($user, $data['password']);
        $this->resetCodeFailures($user, 'reset');
        // Nouveau mot de passe : la connexion par empreinte doit être réactivée sur chaque téléphone
        SecurityService::revokeAllDevices($user);

        return ['message' => 'Mot de passe réinitialisé avec succès. Vous pouvez maintenant vous connecter.'];
    }

    /**
     * Retourner l'utilisateur authentifié
     */
    public function me(): array
    {
        $user = JWTAuth::parseToken()->authenticate();

        return $this->formatUser($user);
    }

    /**
     * Formater les données utilisateur pour la réponse API
     */
    private function formatUser(User $user): array
    {
        return [
            'id'                => $user->id,
            'name'              => $user->name,
            'email'             => $user->email,
            'role'              => $user->role,
            'email_verified_at' => $user->email_verified_at,
            'has_pin'           => $user->hasPin(),
            'created_at'        => $user->created_at,
        ];
    }
}