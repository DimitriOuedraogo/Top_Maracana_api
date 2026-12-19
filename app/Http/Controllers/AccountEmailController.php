<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Http\Requests\Auth\RequestEmailCodeRequest;
use App\Http\Requests\Auth\VerifyEmailCodeRequest;
use App\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * E-mail facultatif du compte (Mon profil) : saisie, code à 6 chiffres envoyé à l'adresse, vérification, retrait.
 * Une fois vérifié, l'organisateur reçoit aussi par e-mail les décisions sur ses Maracanas.
 */
class AccountEmailController extends Controller
{
    public function __construct(
        protected EmailVerificationService $emails
    ) {
    }

    /**
     * @OA\Post(
     *     path="/auth/email",
     *     summary="Ajouter ou changer son e-mail : envoie un code à 6 chiffres à l'adresse (valable 15 minutes)",
     *     description="L'adresse n'est enregistrée qu'après POST /auth/email/verify ; jusque-là l'ancienne (si elle existe) reste active. 60 s entre deux codes, 5 codes par jour.",
     *     tags={"E-mail"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"email"}, @OA\Property(property="email", type="string", example="moussa@gmail.com"))),
     *     @OA\Response(response=200, description="{ success, message, pending_email, expires_in: 900, resend_after: 60 }"),
     *     @OA\Response(response=403, description="forbidden : compte administrateur"),
     *     @OA\Response(response=409, description="email_taken (autre compte) ou email_already_verified (déjà le sien)"),
     *     @OA\Response(response=422, description="E-mail manquant ou invalide (errors.email)"),
     *     @OA\Response(response=429, description="too_many_requests (moins de 60 s) ou email_limit_reached (5 par jour), retry_after")
     * )
     */
    public function store(RequestEmailCodeRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->emails->request($request->user('api'), (string) $request->validated('email')));
    }

    /**
     * @OA\Post(
     *     path="/auth/email/resend",
     *     summary="Renvoyer un code à l'e-mail en attente de vérification",
     *     tags={"E-mail"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="{ success, message, pending_email, expires_in, resend_after }"),
     *     @OA\Response(response=400, description="no_pending_email"),
     *     @OA\Response(response=429, description="too_many_requests ou email_limit_reached, retry_after")
     * )
     */
    public function resend(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->emails->resend($request->user('api')));
    }

    /**
     * @OA\Post(
     *     path="/auth/email/verify",
     *     summary="Vérifier l'e-mail avec le code reçu : l'adresse devient celle du compte",
     *     description="Si une autre adresse était déjà vérifiée, elle reçoit « Ton e-mail a été changé ».",
     *     tags={"E-mail"},
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"code"}, @OA\Property(property="code", type="string", example="482913"))),
     *     @OA\Response(response=200, description="{ success, message, user } (user.email_verified = true)"),
     *     @OA\Response(response=400, description="invalid_code (attempts_left), code_invalidated (5e erreur), code_expired, no_pending_email"),
     *     @OA\Response(response=409, description="email_taken : adresse prise par un autre compte entre-temps")
     * )
     */
    public function verify(VerifyEmailCodeRequest $request): JsonResponse
    {
        return $this->respond(fn () => $this->emails->verify($request->user('api'), (string) $request->validated('code')));
    }

    /**
     * @OA\Delete(
     *     path="/auth/email",
     *     summary="Retirer son e-mail : plus aucun e-mail envoyé",
     *     tags={"E-mail"},
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="{ success, message, user }")
     * )
     */
    public function destroy(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->emails->remove($request->user('api')));
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            return response()->json(['success' => true, ...$action()]);
        } catch (ApiException $e) {
            return $e->render();
        }
    }
}
