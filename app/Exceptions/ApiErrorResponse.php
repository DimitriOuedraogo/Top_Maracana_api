<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Format unique des erreurs de l'API : { success: false, code, message, ...extra }.
 *
 * - ApiException : son propre code (invalid_pin, settings_locked…) ;
 * - erreur métier levée avec un statut HTTP (new \Exception('…', 403)) : code générique selon le statut ;
 * - toute autre erreur : 500 server_error, sans le détail technique hors mode debug.
 */
final class ApiErrorResponse
{
    /** Statut HTTP → code générique (une erreur précise utilise ApiException) */
    public const GENERIC_CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        422 => 'unprocessable',
        429 => 'too_many_requests',
        503 => 'service_unavailable',
    ];

    public const SERVER_ERROR_MESSAGE = 'Erreur serveur. Réessayez plus tard.';

    /**
     * Réponse d'une erreur attrapée par un contrôleur. Les erreurs déjà gérées par le
     * gestionnaire global (validation, authentification, HTTP) lui sont renvoyées telles quelles.
     */
    public static function from(Throwable $e): JsonResponse
    {
        if ($e instanceof ApiException) {
            return $e->render();
        }

        if ($e instanceof ValidationException || $e instanceof AuthenticationException
            || $e instanceof HttpExceptionInterface || $e instanceof ModelNotFoundException) {
            throw $e;
        }

        $status = (int) $e->getCode();
        if (isset(self::GENERIC_CODES[$status]) && $status !== 401) {
            return self::json($status, self::GENERIC_CODES[$status], $e->getMessage());
        }

        report($e);

        return self::serverError($e);
    }

    /** Erreurs HTTP du framework (route inconnue, méthode non autorisée…) */
    public static function fromHttp(HttpExceptionInterface|ModelNotFoundException $e): JsonResponse
    {
        if ($e instanceof ModelNotFoundException) {
            return self::json(404, 'not_found', 'Ressource introuvable.');
        }

        $status = $e->getStatusCode();
        $message = match ($status) {
            404     => 'Ressource introuvable.',
            405     => 'Méthode non autorisée pour cette adresse.',
            default => $e->getMessage() ?: 'Erreur.',
        };

        return self::json($status, self::GENERIC_CODES[$status] ?? ($status >= 500 ? 'server_error' : 'http_error'), $message, [], $e->getHeaders());
    }

    /** Message technique visible seulement en mode debug (jamais de détail SQL en production) */
    public static function serverError(Throwable $e): JsonResponse
    {
        return self::json(500, 'server_error', config('app.debug') ? $e->getMessage() : self::SERVER_ERROR_MESSAGE);
    }

    public static function json(int $status, string $code, string $message, array $extra = [], array $headers = []): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message, ...$extra], $status, $headers);
    }
}
