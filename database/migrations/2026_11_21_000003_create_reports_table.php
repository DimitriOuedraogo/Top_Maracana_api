<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Signalements envoyés par les utilisateurs depuis l'app (un Maracana, une équipe),
 * traités dans le tableau de bord admin.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->uuidMorphs('reportable');                 // compétition ou équipe signalée
            $table->string('reason', 30);                     // fake, fraud, behaviour, inappropriate, other
            $table->text('message')->nullable();
            $table->string('status', 20)->default('open');    // open, resolved, dismissed
            $table->foreignUuid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->string('resolution')->nullable();         // note de l'admin
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
