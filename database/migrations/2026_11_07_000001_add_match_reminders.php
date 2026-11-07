<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rappels avant le match : mémorise chaque envoi pour ne pas l'envoyer deux fois.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->timestamp('reminder_day_sent_at')->nullable();
            $table->timestamp('reminder_soon_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn(['reminder_day_sent_at', 'reminder_soon_sent_at']);
        });
    }
};
