<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minute d'un but facultative : buts reconstitués à partir d'un score saisi sans buteurs
 * (commande matches:backfill-goals), dont la minute est inconnue.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('match_goals', function (Blueprint $table) {
            $table->integer('minute')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('match_goals')->whereNull('minute')->update(['minute' => 0]);
        Schema::table('match_goals', function (Blueprint $table) {
            $table->integer('minute')->nullable(false)->change();
        });
    }
};
