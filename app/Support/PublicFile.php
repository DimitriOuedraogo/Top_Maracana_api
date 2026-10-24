<?php

namespace App\Support;

use App\Http\Middleware\UseRequestRootForPublicFiles;
use Illuminate\Support\Facades\Storage;

/**
 * URL publique d'un fichier du disque "public" (logos d'équipe, affiches).
 * Pendant une requête HTTP, la racine est l'adresse par laquelle la requête est arrivée
 * (voir UseRequestRootForPublicFiles) ; sinon (worker de queue, commandes), APP_URL.
 */
final class PublicFile
{
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        // Déjà une URL complète : renvoyée telle quelle
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        $url = Storage::disk('public')->url($path);

        $appRoot = rtrim((string) config('app.url'), '/');
        $requestRoot = app()->bound(UseRequestRootForPublicFiles::ROOT_BINDING)
            ? rtrim(app(UseRequestRootForPublicFiles::ROOT_BINDING), '/')
            : null;

        // URL relative ("/storage/...") : complétée avec la racine de la requête, sinon APP_URL
        if (str_starts_with($url, '/')) {
            return ($requestRoot ?? $appRoot) . $url;
        }

        // URL basée sur APP_URL : remplacée par la racine de la requête si on en a une
        if ($requestRoot !== null && $appRoot !== '' && str_starts_with($url, $appRoot . '/')) {
            return $requestRoot . substr($url, strlen($appRoot));
        }

        return $url;
    }
}
