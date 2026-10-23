<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Suppression des photos de CNIB des joueurs (la CNIB n'est plus demandée).
 * Utilisée par la migration remove_national_id_from_players_table.
 *
 * TODO: supprimer cette classe une fois la migration appliquée sur tous les environnements.
 */
final class NationalIdPhotoPurger
{
    /**
     * Ne supprime que des chemins relatifs au disque fourni : un chemin absolu, temporaire
     * ou qui remonte l'arborescence est ignoré. Les dossiers vidés par l'opération sont supprimés.
     *
     * @param iterable<?string> $paths
     * @return array{deleted: int, missing: int, ignored: int, removed_dirs: int}
     */
    public static function purge(iterable $paths, Filesystem $disk): array
    {
        $report = ['deleted' => 0, 'missing' => 0, 'ignored' => 0, 'removed_dirs' => 0];
        $directories = [];

        foreach ($paths as $path) {
            $path = trim((string) $path);

            if ($path === '' || self::isUnsafe($path)) {
                $report['ignored']++;
                continue;
            }

            if (!$disk->exists($path)) {
                $report['missing']++;
                continue;
            }

            $disk->delete($path);
            $report['deleted']++;
            $directories[] = dirname($path);
        }

        // Dossiers devenus vides, du plus profond au plus haut (jamais la racine du disque)
        foreach (self::withParents($directories) as $directory) {
            if (empty($disk->files($directory)) && empty($disk->directories($directory))) {
                $disk->deleteDirectory($directory);
                $report['removed_dirs']++;
            }
        }

        return $report;
    }

    private static function isUnsafe(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('#^[a-zA-Z]:[\\\\/]#', $path)
            || str_contains($path, '://')
            || in_array('..', preg_split('#[\\\\/]#', $path), true);
    }

    /** @return list<string> */
    private static function withParents(array $directories): array
    {
        $all = [];
        foreach (array_unique($directories) as $directory) {
            for (; $directory !== '.' && $directory !== '' && $directory !== '/'; $directory = dirname($directory)) {
                $all[$directory] = substr_count($directory, '/');
            }
        }
        arsort($all);

        return array_keys($all);
    }
}
