<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les URL des fichiers publics (logos, affiches) suivent l'adresse par laquelle la requête
 * est arrivée (tunnel ngrok, domaine de production…) au lieu d'APP_URL.
 * Doit passer après TrustProxies pour tenir compte de X-Forwarded-Proto / X-Forwarded-Host.
 */
class UseRequestRootForPublicFiles
{
    public const ROOT_BINDING = 'public_files.root';

    public function handle(Request $request, Closure $next): Response
    {
        app()->instance(self::ROOT_BINDING, $request->getSchemeAndHttpHost());

        return $next($request);
    }
}
