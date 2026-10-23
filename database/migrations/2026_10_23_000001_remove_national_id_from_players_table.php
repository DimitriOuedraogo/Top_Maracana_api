<?php

use App\Support\NationalIdPhotoPurger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * La CNIB des joueurs n'est plus demandée : suppression des données personnelles
 * (photos sur le disque, numéros et chemins en base). IRRÉVERSIBLE : sauvegarder avant.
 */
return new class extends Migration {
    public function up(): void
    {
        // 1. Photos référencées en base, sur le disque public
        $report = NationalIdPhotoPurger::purge(
            DB::table('players')->whereNotNull('national_id_photo')->pluck('national_id_photo'),
            Storage::disk('public')
        );

        $message = "CNIB : {$report['deleted']} fichier(s) supprimé(s), {$report['missing']} référence(s) sans fichier, "
            . "{$report['ignored']} chemin(s) ignoré(s), {$report['removed_dirs']} dossier(s) vide(s) supprimé(s).";

        Log::info($message, $report);
        if (!app()->runningUnitTests()) {
            echo PHP_EOL . '  ' . $message . PHP_EOL;
        }

        // 2. Contrainte d'unicité (absente si la migration a déjà été annulée puis rejouée), puis colonnes
        $hasUniqueIndex = Schema::hasIndex('players', ['national_id_number'], 'unique');

        Schema::table('players', function (Blueprint $table) use ($hasUniqueIndex) {
            if ($hasUniqueIndex) {
                $table->dropUnique(['national_id_number']);
            }
            $table->dropColumn(['national_id_number', 'national_id_photo']);
        });
    }

    public function down(): void
    {
        // Colonnes recréées vides : les données supprimées ne sont pas restaurées
        Schema::table('players', function (Blueprint $table) {
            $table->string('national_id_number')->nullable()->after('full_name');
            $table->string('national_id_photo')->nullable()->after('national_id_number');
        });
    }
};
