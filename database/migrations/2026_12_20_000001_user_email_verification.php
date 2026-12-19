<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E-mail facultatif de l'organisateur, vérifié par un code envoyé à l'adresse.
 * users.email n'est rempli qu'après la vérification : l'adresse en cours de vérification attend dans pending_email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pending_email')->nullable()->after('email_verified_at');
            $table->string('email_code')->nullable()->after('pending_email');
            $table->timestamp('email_code_expires_at')->nullable()->after('email_code');
            $table->timestamp('email_code_sent_at')->nullable()->after('email_code_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['pending_email', 'email_code', 'email_code_expires_at', 'email_code_sent_at']);
        });
    }
};
