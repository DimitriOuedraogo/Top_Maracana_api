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
        if ($request->bearerToken() && auth('api')->user()?->isBlocked()) {
            return self::exception()->render();
        }

        return $next($request);
    }

    public static function exception(): ApiException
    {
        return new ApiException('Ce compte a été suspendu. Contactez le support Top Maracana.', 403, 'account_blocked');
    }
}
