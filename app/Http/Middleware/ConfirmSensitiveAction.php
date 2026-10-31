<?php

namespace App\Http\Middleware;

use App\Services\SecurityService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Action sensible : confirmation exigée sur la requête elle-même, par
 * X-Device-Token (jeton d'appareil du compte connecté) ou X-Confirm-Pin (code secret).
 * Désactivable avec CONFIRM_ACTIONS=false tant que l'app publiée ne l'envoie pas.
 */
class ConfirmSensitiveAction
{
    public function __construct(
        protected SecurityService $security
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!config('security.confirm_actions')) {
            return $next($request);
        }

        $user = auth('api')->user();
        $deviceToken = $request->header('X-Device-Token') ?: null;
        $pin = $request->header('X-Confirm-Pin') ?: null;

        if ($deviceToken !== null) {
            $device = $this->security->ownedDevice($user, $deviceToken);

            if ($device === null) {
                return $this->error(403, ['code' => 'device_invalid', 'message' => 'Appareil non reconnu : confirmez avec votre code secret ou reconnectez-vous.']);
            }

            $device->update(['last_used_at' => now()]);

            return $next($request);
        }

        if ($pin === null) {
            return $this->error(428, ['code' => 'confirmation_required', 'message' => 'Confirmez cette action avec votre code secret ou votre empreinte.']);
        }

        if ($error = $this->security->checkPin($user, $pin)) {
            return $this->error(...$error);
        }

        return $next($request);
    }

    private function error(int $status, array $body): Response
    {
        return response()->json(['success' => false, ...$body], $status);
    }
}
