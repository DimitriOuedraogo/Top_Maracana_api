<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Motif du refus en cours (vidé si l'équipe se réinscrit)
        Schema::table('registrations', function (Blueprint $table) {
            $table->string('rejection_reason')->nullable()->after('status');
            $table->text('rejection_message')->nullable()->after('rejection_reason');
            $table->timestamp('rejected_at')->nullable()->after('rejection_message');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropColumn(['rejection_reason', 'rejection_message', 'rejected_at']);
        });
    }
};
