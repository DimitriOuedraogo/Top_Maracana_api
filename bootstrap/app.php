<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use App\Exceptions\ApiErrorResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Version de l'API : un changement incompatible passera par /api/v2, sans casser les apps installées
        apiPrefix: 'api/v1',
        then: function () {
            // TODO: alias temporaire /api → mêmes routes que /api/v1, le temps que l'app passe à /api/v1.
            // À supprimer AVANT la publication de l'app : sinon les anciennes versions en dépendront.
            Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));

            // Autorisation des canaux privés aussi sous /api/v1 (l'app appelle {API_BASE_URL}/broadcasting/auth)
            Illuminate\Support\Facades\Broadcast::routes(['prefix' => 'api/v1', 'middleware' => ['api', 'auth:api']]);
        },
    )
    // Autorisation des canaux privés avec le JWT du mobile (et non la session web) :
    // POST /api/broadcasting/auth avec "Authorization: Bearer <jwt>"
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:api']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Proxys de confiance : config/trustedproxy.php (TRUSTED_PROXIES). « * » derrière un tunnel (ngrok) ;
        // vide en production sur le VPS, où nginx parle à PHP-FPM sans proxy : sinon n'importe quel client
        // pourrait falsifier son adresse IP (X-Forwarded-For) et contourner les limites par IP.

        // URL des logos et affiches basées sur l'adresse de la requête (après TrustProxies)
        $middleware->append(\App\Http\Middleware\UseRequestRootForPublicFiles::class);

        // Actions sensibles : X-Confirm-Pin ou X-Device-Token exigé (config security.confirm_actions)
        $middleware->alias([
            'confirm' => \App\Http\Middleware\ConfirmSensitiveAction::class,
            'confirm.competition' => \App\Http\Middleware\ConfirmCompetitionDeletion::class,
        ]);

        // Compte bloqué depuis le tableau de bord admin : 403 account_blocked sur toute requête avec son jeton
        $middleware->api(append: [\App\Http\Middleware\EnsureAccountNotBlocked::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
          $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'code'    => 'unauthenticated',
                    'message' => 'Non authentifié.',
                ], 401);
            }
        });

        // Limite de requêtes atteinte : message en français + délai d'attente pour l'app
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                $retryAfter = (int) ($e->getHeaders()['Retry-After'] ?? 60);

                return response()->json([
                    'success'     => false,
                    'code'        => 'too_many_requests',
                    'message'     => "Trop de tentatives. Réessayez dans $retryAfter secondes.",
                    'retry_after' => $retryAfter,
                ], 429, $e->getHeaders());
            }
        });

        // Erreurs de validation : même format, avec un code machine pour l'app
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'code'    => 'validation_failed',
                    'message' => $e->getMessage(),
                    'errors'  => $e->errors(),
                ], $e->status);
            }
        });

        // Route inconnue (dont un identifiant mal formé), méthode non autorisée… : même format
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiErrorResponse::fromHttp($e);
            }
        });

        // Toute autre erreur : 500 server_error, sans détail technique hors mode debug
        $exceptions->render(function (\Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiErrorResponse::serverError($e);
            }
        });
    })->create();
