<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connexion par e-mail + code secret (plus de mot de passe) et vérification
 * d'un nouveau téléphone par un code e-mail. La colonne password n'est plus utilisée.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
            $table->boolean('must_change_pin')->default(false);
            $table->string('device_code')->nullable();
            $table->timestamp('device_code_expires_at')->nullable();
            $table->timestamp('device_code_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['must_change_pin', 'device_code', 'device_code_expires_at', 'device_code_sent_at']);
        });
    }
};
