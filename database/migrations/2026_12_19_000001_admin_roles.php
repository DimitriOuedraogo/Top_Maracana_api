<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rôle des admins secondaires (l'administrateur principal est désigné par ADMIN_PRINCIPAL_EMAIL).
 * Les admins existants deviennent administrateurs Maracanas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('admin_role', 30)->nullable()->after('role');
        });

        DB::table('users')->where('role', 'admin')->update(['admin_role' => 'competitions']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('admin_role');
        });
    }
};
