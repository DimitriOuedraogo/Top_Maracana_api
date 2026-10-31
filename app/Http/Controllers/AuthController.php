<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\VerifyEmailRequest;
use App\Http\Requests\ResendVerificationRequest;
use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\VerifyResetCodeRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Http\Requests\VerifyDeviceRequest;
use App\Http\Requests\ResendDeviceCodeRequest;
use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @OA\Info(
 *     title="Top Maracana API",
 *     version="1.0.0",
 *     description="API de gestion de tournois de football Top Maracana"
 * )
 * @OA\SecurityScheme(
 *     securityScheme="bearerAuth",
 *     type="http",
 *     scheme="bearer",
 *     bearerFormat="JWT"
 * )
 * @OA\Tag(name="Auth", description="Gestion de l'authentification")
 */
class AuthController extends Controller
{
    public function __construct(
        protected AuthService $authService
    ) {}

    /**
     * @OA\Post(
     *     path="/auth/register",
     *     summary="Inscription d'un nouvel utilisateur",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"name","email","pin"},
     *             @OA\Property(property="name", type="string", example="Test User"),
     *             @OA\Property(property="email", type="string", format="email", example="test@example9.com"),
     *             @OA\Property(property="pin", type="string", example="2580", description="Code secret de 4 chiffres (0000, 1234, 4321… refusés)"),
     *             @OA\Property(
     *                 property="role",
     *                 type="string",
     *                 nullable=true,
     *                 enum={"organizer","team_manager"},
     *                 default="organizer",
     *                 example="organizer",
     *                 description="Rôle de l'utilisateur."
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=201,
     *         description="Inscription réussie",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Inscription réussie. Vérifiez votre email.")
     *         )
     *     ),
     *     @OA\Response(response=422, description="Erreur de validation",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="L'email est déjà utilisé.")
     *         )
     *     )
     * )
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->register($request->validated());
            return response()->json(['success' => true, ...$result], 201);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/login",
     *     summary="Connexion par e-mail + code secret",
     *     description="Téléphone connu (device_token valide pour ce compte) : session. Téléphone inconnu : 403 device_verification_required et code à 6 chiffres envoyé par e-mail (puis /auth/verify-device). Le device_token est renouvelé à chaque session : enregistrer celui reçu.",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email","pin","device_name"},
     *             @OA\Property(property="email", type="string", format="email", example="test@example9.com"),
     *             @OA\Property(property="pin", type="string", example="2580"),
     *             @OA\Property(property="device_token", type="string", nullable=true),
     *             @OA\Property(property="device_name", type="string", example="Samsung A54")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Session : { success, message, access_token, token_type, expires_in, user { …, has_pin, must_change_pin }, device_token, device_id }"),
     *     @OA\Response(response=401, description="{ code: invalid_pin, message, attempts_left } ou { code: invalid_credentials } (e-mail inconnu)"),
     *     @OA\Response(response=403, description="{ code: device_verification_required } (nouveau téléphone, code envoyé) ou { code: email_not_verified }"),
     *     @OA\Response(response=423, description="{ code: pin_locked, message, retry_after: 900 } après 5 erreurs"),
     *     @OA\Response(response=429, description="{ code: too_many_requests, retry_after }")
     * )
     */
    public function login(LoginRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->login($request->validated());
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/logout",
     *     summary="Déconnexion de l'utilisateur connecté",
     *     tags={"Auth"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Déconnexion réussie",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Déconnexion réussie.")
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Non authentifié.")
     *         )
     *     )
     * )
     */
    public function logout(): JsonResponse
    {
        try {
            $result = $this->authService->logout();
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/refresh",
     *     summary="Rafraîchir le token JWT",
     *     tags={"Auth"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Token rafraîchi avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="token", type="string", example="eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9..."),
     *             @OA\Property(property="token_type", type="string", example="bearer"),
     *             @OA\Property(property="expires_in", type="integer", example=3600)
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Non authentifié.")
     *         )
     *     )
     * )
     */
    public function refresh(): JsonResponse
    {
        try {
            $result = $this->authService->refreshToken();
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Get(
     *     path="/auth/me",
     *     summary="Récupérer les informations de l'utilisateur connecté",
     *     tags={"Auth"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Informations de l'utilisateur",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="user", type="object",
     *                 @OA\Property(property="id", type="string", format="uuid", example="550e8400-e29b-41d4-a716-446655440000"),
     *                 @OA\Property(property="name", type="string", example="Dimitri Ouedraogo"),
     *                 @OA\Property(property="email", type="string", format="email", example="dimitri@test.com"),
     *                 @OA\Property(property="role", type="string", enum={"organizer","team_manager"}, example="organizer"),
     *                 @OA\Property(property="email_verified_at", type="string", format="date-time", nullable=true, example="2026-03-07T14:00:00.000000Z"),
     *                 @OA\Property(property="created_at", type="string", format="date-time", example="2026-03-07T13:00:00.000000Z"),
     *                 @OA\Property(property="updated_at", type="string", format="date-time", example="2026-03-07T13:00:00.000000Z")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=401, description="Non authentifié",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Non authentifié.")
     *         )
     *     )
     * )
     */
    public function me(): JsonResponse
    {
        try {
            $user = $this->authService->me();
            return response()->json(['success' => true, 'user' => $user], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/verify-email",
     *     summary="Vérifier l'email avec le code OTP",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email","code","device_name"},
     *             @OA\Property(property="email", type="string", format="email", example="test@example9.com"),
     *             @OA\Property(property="code", type="string", example="123456", description="Code OTP reçu par email"),
     *             @OA\Property(property="device_name", type="string", example="Samsung A54")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Email vérifié : session (connecté directement, ce téléphone devient reconnu)",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Email vérifié avec succès.")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Code invalide ou expiré",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Code invalide ou expiré.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Utilisateur introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Utilisateur introuvable.")
     *         )
     *     )
     * )
     */
    public function verifyEmail(VerifyEmailRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->verifyEmail($request->email, $request->code, $request->device_name);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/resend-verification",
     *     summary="Renvoyer le code OTP de vérification",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email"},
     *             @OA\Property(property="email", type="string", format="email", example="dimitri@test.com")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Code renvoyé avec succès",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Code renvoyé avec succès.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Utilisateur introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Utilisateur introuvable.")
     *         )
     *     )
     * )
     */
    public function resendVerification(ResendVerificationRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->resendVerificationCode($request->email);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/forgot-password",
     *     summary="Code secret oublié (non connecté) : demander un code de réinitialisation par e-mail",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email"},
     *             @OA\Property(property="email", type="string", format="email", example="dimitri@test.com")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Code de réinitialisation envoyé",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Code de réinitialisation envoyé.")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Utilisateur introuvable",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Utilisateur introuvable.")
     *         )
     *     )
     * )
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->forgotPassword($request->email);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/verify-reset-code",
     *     summary="Vérifier le code de réinitialisation avant de choisir un nouveau code secret",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email","code"},
     *             @OA\Property(property="email", type="string", format="email", example="dimitri@test.com"),
     *             @OA\Property(property="code", type="string", example="123456", description="Code OTP reçu par email")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Code valide",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Code valide.")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Code invalide ou expiré",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Code invalide ou expiré.")
     *         )
     *     )
     * )
     */
    public function verifyResetCode(VerifyResetCodeRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->verifyResetCode($request->email, $request->code);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/reset-password",
     *     summary="Code secret oublié : nouveau code secret avec le code reçu par e-mail → session",
     *     description="Débloque le compte, révoque les autres téléphones ; ce téléphone devient reconnu.",
     *     tags={"Auth"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email","code","pin","device_name"},
     *             @OA\Property(property="email", type="string", format="email", example="dimitri@test.com"),
     *             @OA\Property(property="code", type="string", example="123456", description="Code OTP reçu par email"),
     *             @OA\Property(property="pin", type="string", example="2580"),
     *             @OA\Property(property="device_name", type="string", example="Samsung A54")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Session",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="message", type="string", example="Mot de passe réinitialisé avec succès.")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Code invalide ou expiré",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=false),
     *             @OA\Property(property="message", type="string", example="Code invalide ou expiré.")
     *         )
     *     )
     * )
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->resetPassword(
                $request->only('email', 'code', 'pin', 'device_name')
            );
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/verify-device",
     *     summary="Vérifier un nouveau téléphone avec le code reçu par e-mail → session (nouveau device_token)",
     *     description="Le code n'existe qu'après un bon code secret sur /auth/login. Erreurs 400 : invalid_code (attempts_left), code_invalidated, code_expired, no_pending_code.",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"email","code","device_name"},
     *         @OA\Property(property="email", type="string", format="email"),
     *         @OA\Property(property="code", type="string", example="482913"),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=200, description="Session"),
     *     @OA\Response(response=400, description="{ code, message } (ex. « Code incorrect. Il vous reste 4 essai(s). »)")
     * )
     */
    public function verifyDevice(VerifyDeviceRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->verifyDevice($request->email, $request->code, $request->device_name);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/resend-device-code",
     *     summary="Renvoyer le code « nouveau téléphone » (60 s minimum entre deux envois)",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"email"}, @OA\Property(property="email", type="string", format="email"))),
     *     @OA\Response(response=200, description="Code renvoyé"),
     *     @OA\Response(response=400, description="{ code: no_pending_code } : se reconnecter avec le code secret"),
     *     @OA\Response(response=429, description="{ code: too_many_requests, retry_after }")
     * )
     */
    public function resendDeviceCode(ResendDeviceCodeRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->resendDeviceCode($request->email);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function updateDeviceToken(Request $request): JsonResponse
    {
        $request->validate(['fcm_token' => 'required|string']);

        // Un token FCM identifie un téléphone : s'il était enregistré sur un autre compte
        // (autre utilisateur connecté avant sur ce téléphone), on l'en retire pour qu'il
        // ne reçoive plus les push de cet ancien compte.
        DB::transaction(function () use ($request) {
            User::where('fcm_token', $request->fcm_token)
                ->where('id', '!=', $request->user()->id)
                ->update(['fcm_token' => null]);

            $request->user()->update(['fcm_token' => $request->fcm_token]);
        });

        return response()->json(['success' => true, 'message' => 'Token enregistré.']);
    }

    private function handleException(\Exception $e): JsonResponse
    {
        if ($e instanceof ApiException) {
            return $e->render();
        }

        $code = in_array($e->getCode(), [400, 401, 403, 404, 422]) ? $e->getCode() : 500;
        if ($code === 500) {
            report($e); // ex. échec d'envoi d'e-mail : visible dans storage/logs/laravel.log
        }
        return response()->json(['success' => false, 'code' => $code === 500 ? 'server_error' : 'error', 'message' => $e->getMessage()], $code);
    }
}