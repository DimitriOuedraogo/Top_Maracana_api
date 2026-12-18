<?php

namespace App\Http\Middleware;

use App\Models\Competition;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suppression d'un Maracana : confirmation (code secret ou empreinte) seulement une fois publié.
 * Brouillon, en attente ou échoué : ni équipe ni argent en jeu, une simple confirmation dans l'app suffit.
 */
class ConfirmCompetitionDeletion
{
    public function __construct(
        protected ConfirmSensitiveAction $confirm
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) $request->route('id');
        $status = Str::isUuid($id) ? Competition::whereKey($id)->value('status') : null;

        if ($status !== null && in_array($status, Competition::UNPUBLISHED_STATUSES, true)) {
            return $next($request);
        }

        return $this->confirm->handle($request, $next);
    }
}
