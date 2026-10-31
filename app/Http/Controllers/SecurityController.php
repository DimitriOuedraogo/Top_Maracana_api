<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\BiometricLoginRequest;
use App\Http\Requests\Auth\ResetPinRequest;
use App\Http\Requests\Auth\StoreDeviceRequest;
use App\Http\Requests\Auth\StorePinRequest;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Code secret de l'organisateur et connexion par empreinte (jeton d'appareil).
 * Les actions sensibles se confirment avec X-Confirm-Pin ou X-Device-Token
 * (middleware ConfirmSensitiveAction).
 */
class SecurityController extends Controller
{
    public function __construct(
        protected SecurityService $security
    ) {
    }

    /**
     * @OA\Post(
     *     path="/auth/pin",
     *     summary="Créer ou remplacer le code secret (4 chiffres)",
     *     description="Mot de passe exigé. Refusé : pas exactement 4 chiffres, chiffres identiques (0000…), suites croissantes ou décroissantes (1234, 4321…).",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"pin", "password"},
     *         @OA\Property(property="pin", type="string", example="2580"),
     *         @OA\Property(property="password", type="string", format="password")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, has_pin: true }"),
     *     @OA\Response(response=422, description="Code invalide ou trop facile (errors.pin), mot de passe incorrect (errors.password)")
     * )
     */
    public function storePin(StorePinRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->setPin($request->user('api'), (string) $request->validated('pin'), $request->validated('password')));
    }

    /**
     * @OA\Post(
     *     path="/auth/pin/forgot",
     *     summary="Code secret oublié : envoie un code de vérification à 6 chiffres par e-mail (valable 10 minutes)",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="E-mail envoyé"),
     *     @OA\Response(response=429, description="Trop de demandes")
     * )
     */
    public function forgotPin(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->forgotPin($request->user('api')));
    }

    /**
     * @OA\Post(
     *     path="/auth/pin/reset",
     *     summary="Remplacer le code secret avec le code reçu par e-mail (débloque le code secret)",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"code", "pin"},
     *         @OA\Property(property="code", type="string", example="482913"),
     *         @OA\Property(property="pin", type="string", example="2580")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, has_pin: true }"),
     *     @OA\Response(response=422, description="Code e-mail faux ou expiré (errors.code), code secret invalide (errors.pin)")
     * )
     */
    public function resetPin(ResetPinRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->resetPin($request->user('api'), $request->validated('code'), (string) $request->validated('pin')));
    }

    /**
     * @OA\Post(
     *     path="/auth/devices",
     *     summary="Activer l'empreinte sur ce téléphone : renvoie un jeton d'appareil (à garder dans le stockage sécurisé)",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"password", "device_name"},
     *         @OA\Property(property="password", type="string", format="password"),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=201, description="{ success, message, device_token, device_id }"),
     *     @OA\Response(response=422, description="Mot de passe incorrect (errors.password)")
     * )
     */
    public function storeDevice(StoreDeviceRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->registerDevice($request->user('api'), $request->validated('password'), $request->validated('device_name')), 201);
    }

    /**
     * @OA\Post(
     *     path="/auth/biometric",
     *     summary="Connexion par empreinte avec le jeton d'appareil (même réponse que /auth/login)",
     *     tags={"Sécurité"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"device_token"},
     *         @OA\Property(property="device_token", type="string")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, access_token, token_type, expires_in, user (avec has_pin) }"),
     *     @OA\Response(response=401, description="Jeton invalide ou révoqué : { code: device_invalid, message }"),
     *     @OA\Response(response=429, description="Trop de tentatives")
     * )
     */
    public function biometric(BiometricLoginRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->biometricLogin($request->validated('device_token')));
    }

    /**
     * @OA\Delete(
     *     path="/auth/devices/current",
     *     summary="Désactiver l'empreinte sur ce téléphone (révoque le jeton envoyé dans X-Device-Token)",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="X-Device-Token", in="header", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Jeton révoqué"),
     *     @OA\Response(response=403, description="Jeton inconnu, déjà révoqué ou d'un autre compte : { code: device_invalid }")
     * )
     */
    public function destroyCurrentDevice(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->revokeDevice($request->user('api'), $request->header('X-Device-Token') ?: null));
    }

    private function respond(callable $action, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$action()], $status);
        } catch (\Exception $e) {
            // Jeton d'appareil refusé ; le reste (422 avec errors.{champ}, erreurs serveur) suit le traitement standard
            if (!in_array($e->getCode(), [401, 403], true) || $e instanceof ValidationException) {
                throw $e;
            }

            return response()->json(['success' => false, 'code' => 'device_invalid', 'message' => $e->getMessage()], $e->getCode());
        }
    }
}
