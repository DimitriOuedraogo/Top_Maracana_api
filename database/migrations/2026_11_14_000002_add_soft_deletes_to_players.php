<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un joueur retiré de l'effectif est archivé (et non supprimé) : ses buts, cartons et
 * sélections passées restent dans l'historique des matchs et des classements.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('players', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('players', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
