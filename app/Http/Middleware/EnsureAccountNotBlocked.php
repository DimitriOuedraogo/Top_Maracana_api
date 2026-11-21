<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Compte bloqué depuis le tableau de bord admin : toute requête avec son jeton est refusée,
 * même si la session a été ouverte avant le blocage.
 */
class EnsureAccountNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->bearerToken() ? auth('api')->user() : null;
        if ($user?->isBlocked()) {
            return self::exception($user)->render();
        }

        return $next($request);
    }

    /**
     * 403 account_blocked ; blocked_until (ISO 8601) pour une suspension temporaire ;
     * support { phone, email } quand le contact est configuré (SUPPORT_PHONE / SUPPORT_EMAIL).
     */
    public static function exception(?\App\Models\User $user = null): ApiException
    {
        $until = $user?->blocked_until;
        $support = array_filter(config('support'));

        return new ApiException(
            $until ? 'Ce compte est suspendu jusqu\'au ' . $until->format('d/m/Y à H:i') . '. Contactez le support Top Maracana.'
                   : 'Ce compte a été suspendu. Contactez le support Top Maracana.',
            403,
            'account_blocked',
            ($until ? ['blocked_until' => $until->toIso8601String()] : []) + ($support ? ['support' => $support] : [])
        );
    }
}
