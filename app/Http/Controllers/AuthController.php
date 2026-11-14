<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\VerifyPhoneRequest;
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
 * @OA\Tag(name="Auth", description="Authentification par numéro de téléphone + code secret, codes à 6 chiffres par SMS")
 * @OA\Schema(
 *     schema="AuthUser",
 *     @OA\Property(property="id", type="string", format="uuid"),
 *     @OA\Property(property="name", type="string", example="Awa Traoré"),
 *     @OA\Property(property="phone", type="string", nullable=true, example="+22670123456", description="Format E.164"),
 *     @OA\Property(property="phone_verified_at", type="string", format="date-time", nullable=true),
 *     @OA\Property(property="email", type="string", nullable=true, example=null, description="Comptes créés avant le passage au téléphone uniquement"),
 *     @OA\Property(property="role", type="string", enum={"organizer","team_manager","admin"}),
 *     @OA\Property(property="has_pin", type="boolean", example=true),
 *     @OA\Property(property="must_change_pin", type="boolean", example=false),
 *     @OA\Property(property="created_at", type="string", format="date-time")
 * )
 *
 * Numéro (champ phone) : « 70 12 34 56 », « 70123456 », « +22670123456 » ou « 0022670123456 », enregistré en +22670123456.
 * Invalide : 422 validation_failed, errors.phone.
 * Limites des SMS (toutes routes) : 2 min entre deux SMS au même numéro (429 too_many_requests, retry_after),
 * 3 par numéro et par 24 h (429 sms_limit_reached, retry_after), par IP (429 too_many_requests),
 * plafond global par jour (503 sms_unavailable).
 */
class AuthController extends Controller
{
    public function __construct(
        protected AuthService $authService
    ) {}

    /**
     * @OA\Post(
     *     path="/auth/register",
     *     summary="Inscription : un seul SMS de vérification, une fois toutes les données valides",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"name","phone","pin"},
     *         @OA\Property(property="name", type="string", example="Awa Traoré"),
     *         @OA\Property(property="phone", type="string", example="70 12 34 56"),
     *         @OA\Property(property="pin", type="string", example="2580", description="Code secret de 4 chiffres (0000, 1234, 4321… refusés)"),
     *         @OA\Property(property="role", type="string", enum={"organizer","team_manager"}, example="organizer")
     *     )),
     *     @OA\Response(response=201, description="{ success, message: « Inscription réussie. Un code a été envoyé au +226 70 •• •• 56 », user }"),
     *     @OA\Response(response=422, description="validation_failed (errors.phone : invalide, hors pays autorisés ou déjà utilisé ; errors.pin…)"),
     *     @OA\Response(response=429, description="too_many_requests ou sms_limit_reached, avec retry_after"),
     *     @OA\Response(response=503, description="sms_unavailable")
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
     *     summary="Connexion par numéro + code secret",
     *     description="Téléphone connu (device_token valide pour ce compte) : session. Téléphone inconnu, après un bon code secret : 403 device_verification_required et code envoyé par SMS (puis /auth/verify-device). Numéro non vérifié : 403 phone_not_verified, sans SMS. Le device_token est renouvelé à chaque session : enregistrer celui reçu.",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"phone","pin","device_name"},
     *         @OA\Property(property="phone", type="string", example="+22670123456"),
     *         @OA\Property(property="pin", type="string", example="2580"),
     *         @OA\Property(property="device_token", type="string", nullable=true),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=200, description="Session : { success, message, access_token, token_type, expires_in, user, device_token, device_id }"),
     *     @OA\Response(response=401, description="invalid_pin (attempts_left) ou invalid_credentials (numéro inconnu)"),
     *     @OA\Response(response=403, description="device_verification_required (SMS envoyé), phone_not_verified (aucun SMS) ou pin_not_set"),
     *     @OA\Response(response=423, description="pin_locked, retry_after"),
     *     @OA\Response(response=429, description="too_many_requests ou sms_limit_reached, retry_after"),
     *     @OA\Response(response=503, description="sms_unavailable")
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
     *     @OA\Response(response=200, description="{ success, message: « Déconnexion réussie. » }"),
     *     @OA\Response(response=401, description="unauthenticated")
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
     *     @OA\Response(response=200, description="{ success, access_token, token_type, expires_in }"),
     *     @OA\Response(response=401, description="unauthenticated")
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
     *     summary="Utilisateur connecté",
     *     tags={"Auth"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="Utilisateur",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="user", ref="#/components/schemas/AuthUser")
     *         )
     *     ),
     *     @OA\Response(response=401, description="unauthenticated")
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
     *     path="/auth/verify-phone",
     *     summary="Vérifier le numéro avec le code reçu par SMS → session (ce téléphone devient reconnu)",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"phone","code","device_name"},
     *         @OA\Property(property="phone", type="string", example="+22670123456"),
     *         @OA\Property(property="code", type="string", example="482913"),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=200, description="Session"),
     *     @OA\Response(response=400, description="invalid_code (attempts_left), code_invalidated, code_expired, no_pending_code, already_verified"),
     *     @OA\Response(response=404, description="account_not_found")
     * )
     */
    public function verifyPhone(VerifyPhoneRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->verifyPhone($request->phone, $request->code, $request->device_name);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/resend-verification",
     *     summary="Renvoyer le code de vérification du numéro par SMS (seul moyen d'en recevoir un nouveau)",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"phone"}, @OA\Property(property="phone", type="string", example="+22670123456"))),
     *     @OA\Response(response=200, description="{ success, message: « Un nouveau code a été envoyé au +226 70 •• •• 56 » }"),
     *     @OA\Response(response=400, description="already_verified"),
     *     @OA\Response(response=404, description="account_not_found"),
     *     @OA\Response(response=429, description="too_many_requests ou sms_limit_reached, retry_after"),
     *     @OA\Response(response=503, description="sms_unavailable")
     * )
     */
    public function resendVerification(ResendVerificationRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->resendVerificationCode($request->phone);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/forgot-password",
     *     summary="Code secret oublié (non connecté) : code par SMS si le numéro a un compte",
     *     description="Même réponse, et mêmes limites, que le numéro ait un compte ou non.",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"phone"}, @OA\Property(property="phone", type="string", example="+22670123456"))),
     *     @OA\Response(response=200, description="{ success, message: « Si un compte existe pour le +226 70 •• •• 56, un code lui a été envoyé par SMS. » }"),
     *     @OA\Response(response=429, description="too_many_requests ou sms_limit_reached, retry_after"),
     *     @OA\Response(response=503, description="sms_unavailable")
     * )
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->forgotPassword($request->phone);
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
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"phone","code"},
     *         @OA\Property(property="phone", type="string", example="+22670123456"),
     *         @OA\Property(property="code", type="string", example="482913")
     *     )),
     *     @OA\Response(response=200, description="Code valide"),
     *     @OA\Response(response=400, description="invalid_code (attempts_left), code_invalidated, code_expired, no_pending_code")
     * )
     */
    public function verifyResetCode(VerifyResetCodeRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->verifyResetCode($request->phone, $request->code);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/reset-password",
     *     summary="Code secret oublié : nouveau code secret avec le code reçu par SMS → session",
     *     description="Débloque le compte, révoque les autres téléphones ; ce téléphone devient reconnu et le numéro est considéré comme vérifié.",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"phone","code","pin","device_name"},
     *         @OA\Property(property="phone", type="string", example="+22670123456"),
     *         @OA\Property(property="code", type="string", example="482913"),
     *         @OA\Property(property="pin", type="string", example="2580"),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=200, description="Session"),
     *     @OA\Response(response=400, description="invalid_code (attempts_left), code_invalidated, code_expired, no_pending_code")
     * )
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->resetPassword(
                $request->only('phone', 'code', 'pin', 'device_name')
            );
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/verify-device",
     *     summary="Vérifier un nouveau téléphone avec le code reçu par SMS → session (nouveau device_token)",
     *     description="Le code n'existe qu'après un bon code secret sur /auth/login.",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"phone","code","device_name"},
     *         @OA\Property(property="phone", type="string", example="+22670123456"),
     *         @OA\Property(property="code", type="string", example="482913"),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=200, description="Session"),
     *     @OA\Response(response=400, description="invalid_code (attempts_left), code_invalidated, code_expired, no_pending_code")
     * )
     */
    public function verifyDevice(VerifyDeviceRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->verifyDevice($request->phone, $request->code, $request->device_name);
            return response()->json(['success' => true, ...$result], 200);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @OA\Post(
     *     path="/auth/resend-device-code",
     *     summary="Renvoyer le code « nouveau téléphone » par SMS",
     *     tags={"Auth"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"phone"}, @OA\Property(property="phone", type="string", example="+22670123456"))),
     *     @OA\Response(response=200, description="Code renvoyé"),
     *     @OA\Response(response=400, description="no_pending_code : se reconnecter avec le code secret"),
     *     @OA\Response(response=429, description="too_many_requests ou sms_limit_reached, retry_after"),
     *     @OA\Response(response=503, description="sms_unavailable")
     * )
     */
    public function resendDeviceCode(ResendDeviceCodeRequest $request): JsonResponse
    {
        try {
            $result = $this->authService->resendDeviceCode($request->phone);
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
            report($e); // visible dans storage/logs/laravel.log
        }
        return response()->json(['success' => false, 'code' => $code === 500 ? 'server_error' : 'error', 'message' => $e->getMessage()], $code);
    }
}
