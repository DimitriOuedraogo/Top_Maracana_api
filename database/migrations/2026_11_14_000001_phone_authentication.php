<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le numéro de téléphone remplace l'e-mail : codes envoyés par SMS, stockés hashés,
 * et journal des SMS pour les limites. L'e-mail reste pour les comptes existants.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('email')->nullable()->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('email_verification_code', 'phone_verification_code');
            $table->renameColumn('email_verification_expires_at', 'phone_verification_expires_at');
        });

        // Les codes étaient stockés en clair sur 6 caractères : ils seront hashés
        DB::table('users')->update(['phone_verification_code' => null, 'password_reset_code' => null]);
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_verification_code')->nullable()->change();
            $table->string('password_reset_code')->nullable()->change();
        });

        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            $table->string('purpose', 20);
            $table->string('status', 10);
            $table->string('ip', 45)->nullable();
            $table->uuid('user_id')->nullable();
            $table->timestamps();

            $table->index(['phone', 'created_at']);
            $table->index(['ip', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');

        DB::table('users')->update(['phone_verification_code' => null, 'password_reset_code' => null]);
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_verification_code', 6)->nullable()->change();
            $table->string('password_reset_code', 6)->nullable()->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('phone_verification_code', 'email_verification_code');
            $table->renameColumn('phone_verification_expires_at', 'email_verification_expires_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropColumn(['phone', 'phone_verified_at']);
        });
        // email redevient obligatoire seulement si aucun compte n'en est dépourvu
        if (!DB::table('users')->whereNull('email')->exists()) {
            Schema::table('users', fn (Blueprint $table) => $table->string('email')->nullable(false)->change());
        }
    }
};
