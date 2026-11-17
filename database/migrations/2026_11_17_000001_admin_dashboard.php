<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tableau de bord admin : blocage des comptes, double authentification des admins,
 * masquage des compétitions, journal des actions admin.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('blocked_at')->nullable();
            $table->string('blocked_reason')->nullable();
            // Google Authenticator des admins (chiffrés par le modèle)
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
        });

        Schema::table('competitions', function (Blueprint $table) {
            $table->timestamp('hidden_at')->nullable();
            $table->string('hidden_reason')->nullable();
        });

        // Les sessions web (connexion admin) référencent un utilisateur dont l'id est un UUID, pas un entier
        Schema::table('sessions', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
        Schema::table('sessions', function (Blueprint $table) {
            $table->uuid('user_id')->nullable()->index();
        });

        Schema::create('admin_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 50);
            $table->string('subject_type')->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->string('subject_label')->nullable();   // nom lisible, gardé même si l'élément est supprimé
            $table->json('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_actions');

        Schema::table('sessions', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
        Schema::table('sessions', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->index();
        });

        Schema::table('competitions', function (Blueprint $table) {
            $table->dropColumn(['hidden_at', 'hidden_reason']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['blocked_at', 'blocked_reason', 'app_authentication_secret', 'app_authentication_recovery_codes']);
        });
    }
};
