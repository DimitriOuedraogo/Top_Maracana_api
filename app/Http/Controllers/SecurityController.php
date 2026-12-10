<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Requests\Auth\BiometricLoginRequest;
use App\Http\Requests\Auth\DisableBiometricRequest;
use App\Http\Requests\Auth\EnableBiometricRequest;
use App\Http\Requests\Auth\ResetPinRequest;
use App\Http\Requests\Auth\StorePinRequest;
use App\Services\SecurityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Code secret (changement, oubli en étant connecté) et connexion par empreinte (jeton d'appareil).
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
     *     summary="Changer son code secret (code actuel exigé)",
     *     description="Code actuel faux : 403 invalid_pin (attempts_left), puis 423 pin_locked au 5e essai (même compteur que la connexion). Remet must_change_pin à false. Nouveau code : 4 chiffres, ni chiffres identiques ni suite, différent de l'actuel.",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"current_pin", "pin"},
     *         @OA\Property(property="current_pin", type="string", example="1234"),
     *         @OA\Property(property="pin", type="string", example="2580")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, user }"),
     *     @OA\Response(response=403, description="{ code: invalid_pin, message, attempts_left }"),
     *     @OA\Response(response=422, description="Nouveau code invalide ou trop facile (errors.pin)"),
     *     @OA\Response(response=423, description="{ code: pin_locked, message, retry_after }")
     * )
     */
    public function storePin(StorePinRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->changePin($request->user('api'), (string) $request->validated('current_pin'), (string) $request->validated('pin')));
    }

    /**
     * @OA\Post(
     *     path="/auth/pin/forgot",
     *     summary="Code secret oublié (connecté) : envoie un code de vérification à 6 chiffres par SMS (valable 15 minutes)",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="{ success, message: « Un code de vérification a été envoyé au +226 70 •• •• 56 » }"),
     *     @OA\Response(response=422, description="phone_missing : compte sans numéro"),
     *     @OA\Response(response=429, description="too_many_requests ou sms_limit_reached, retry_after"),
     *     @OA\Response(response=503, description="sms_unavailable")
     * )
     */
    public function forgotPin(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->forgotPin($request->user('api')));
    }

    /**
     * @OA\Post(
     *     path="/auth/pin/reset",
     *     summary="Remplacer le code secret avec le code reçu par SMS (connecté ; débloque le code secret)",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"code", "pin"},
     *         @OA\Property(property="code", type="string", example="482913"),
     *         @OA\Property(property="pin", type="string", example="2580")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, has_pin: true }"),
     *     @OA\Response(response=422, description="Code SMS faux ou expiré (errors.code), code secret invalide (errors.pin)")
     * )
     */
    public function resetPin(ResetPinRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->resetPin($request->user('api'), $request->validated('code'), (string) $request->validated('pin')));
    }

    /**
     * @OA\Post(
     *     path="/auth/biometric",
     *     summary="Connexion par empreinte avec le jeton d'appareil (même réponse que /auth/login, jeton renouvelé)",
     *     description="Seulement sur un appareil où l'empreinte a été activée (POST /auth/biometric/enable).",
     *     tags={"Sécurité"},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"device_token"},
     *         @OA\Property(property="device_token", type="string")
     *     )),
     *     @OA\Response(response=200, description="Session"),
     *     @OA\Response(response=401, description="Jeton invalide, révoqué ou empreinte non activée : { code: device_invalid, message }"),
     *     @OA\Response(response=429, description="Trop de tentatives")
     * )
     */
    public function biometric(BiometricLoginRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->security->biometricLogin($request->validated('device_token')));
    }

    /**
     * @OA\Post(
     *     path="/auth/biometric/enable",
     *     summary="Activer l'empreinte sur ce téléphone (code secret obligatoire)",
     *     description="Code secret exigé dans X-Confirm-Pin, même si CONFIRM_ACTIONS est désactivé ; X-Device-Token n'est pas accepté (on n'active pas l'empreinte avec l'empreinte). Appareil du device_token s'il appartient au compte, sinon un nouvel appareil. Le jeton est renouvelé : enregistrer celui reçu.",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="X-Confirm-Pin", in="header", required=true, @OA\Schema(type="string", example="2580")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"device_name"},
     *         @OA\Property(property="device_token", type="string", nullable=true),
     *         @OA\Property(property="device_name", type="string", example="Samsung A54")
     *     )),
     *     @OA\Response(response=200, description="{ success, message, device_token, device_id }"),
     *     @OA\Response(response=403, description="{ code: invalid_pin, message, attempts_left } ou pin_not_set"),
     *     @OA\Response(response=423, description="{ code: pin_locked, message, retry_after }"),
     *     @OA\Response(response=428, description="{ code: confirmation_required } : X-Confirm-Pin manquant")
     * )
     */
    public function enableBiometric(EnableBiometricRequest $request): JsonResponse
    {
        $user = $request->user('api');
        $pin = $request->header('X-Confirm-Pin') ?: null;

        if ($pin === null) {
            return response()->json(['success' => false, 'code' => 'confirmation_required',
                'message' => 'Confirmez avec votre code secret pour activer l\'empreinte.'], 428);
        }
        if ($error = $this->security->checkPin($user, $pin)) {
            [$status, $body] = $error;

            return response()->json(['success' => false, ...$body], $status);
        }

        return $this->respond(fn () => $this->security->enableBiometric($user, $request->validated('device_token'), $request->validated('device_name')));
    }

    /**
     * @OA\Delete(
     *     path="/auth/biometric",
     *     summary="Retirer l'empreinte de ce téléphone",
     *     description="Le téléphone reste connecté ; l'empreinte n'y fonctionne plus jusqu'à sa réactivation. 204 aussi pour un jeton inconnu.",
     *     tags={"Sécurité"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"device_token"}, @OA\Property(property="device_token", type="string"))),
     *     @OA\Response(response=204, description="Empreinte retirée")
     * )
     */
    public function disableBiometric(DisableBiometricRequest $request): Response
    {
        $this->security->disableBiometric($request->user('api'), $request->validated('device_token'));

        return response()->noContent();
    }

    /**
     * @OA\Delete(
     *     path="/auth/devices/current",
     *     summary="Oublier ce téléphone (révoque le jeton envoyé dans X-Device-Token)",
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

    /** Erreurs ApiException avec leur code ; le reste (422 errors.{champ}, erreurs serveur) suit le traitement standard */
    private function respond(callable $action): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$action()]);
        } catch (ApiException $e) {
            return $e->render();
        }
    }
}
