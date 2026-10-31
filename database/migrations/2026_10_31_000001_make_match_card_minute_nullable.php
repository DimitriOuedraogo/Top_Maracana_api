<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minute d'un carton facultative : résultat saisi d'un coup après le match
 * (PUT /matches/{id}/result), sans les minutes.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('match_cards', function (Blueprint $table) {
            $table->integer('minute')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('match_cards')->whereNull('minute')->update(['minute' => 0]);
        Schema::table('match_cards', function (Blueprint $table) {
            $table->integer('minute')->nullable(false)->change();
        });
    }
};
