<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plus de SMS pour vérifier un nouveau téléphone : le code secret suffit à se connecter.
 * L'empreinte s'active par appareil, avec le code secret (biometric_enabled_at) ;
 * les appareils existants partent sans empreinte : les utilisateurs la réactivent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->timestamp('biometric_enabled_at')->nullable()->after('token_hash');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['device_code', 'device_code_expires_at', 'device_code_sent_at']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('device_code')->nullable();
            $table->timestamp('device_code_expires_at')->nullable();
            $table->timestamp('device_code_sent_at')->nullable();
        });

        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropColumn('biometric_enabled_at');
        });
    }
};
