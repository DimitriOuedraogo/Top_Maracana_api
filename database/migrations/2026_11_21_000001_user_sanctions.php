<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sanctions graduées : avertissement, suspension temporaire (levée automatiquement), suspension définitive.
 * users.blocked_* garde l'état courant ; user_sanctions garde l'historique.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('blocked_until')->nullable(); // null = définitive
        });

        Schema::create('user_sanctions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);                 // warning, temporary, permanent
            $table->string('reason');
            $table->timestamp('ends_at')->nullable();   // fin d'une suspension temporaire
            $table->timestamp('lifted_at')->nullable(); // levée avant la fin par un admin
            $table->foreignUuid('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sanctions');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('blocked_until');
        });
    }
};
