<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SMS réellement transmis à l'agrégateur : coût, statut de remise, réponse brute.
 * (sms_messages compte les demandes de codes pour les limites, y compris celles sans envoi.)
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('sms_logs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->default('aqilas');
            $table->string('type', 30);                         // code, convocation, reminder, result, manual
            $table->string('bulk_id')->nullable()->index();
            $table->string('recipient', 20);
            $table->text('text');                               // codes de vérification masqués
            $table->unsignedSmallInteger('segments')->default(1);
            $table->decimal('cost', 10, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('status', 20)->default('queued');    // queued, pending, delivered, failed, unknown
            $table->string('provider_status', 40)->nullable();  // DELIVERY_SUCCESS, PENDING…
            $table->json('response')->nullable();
            $table->text('error')->nullable();
            $table->nullableUuidMorphs('smsable');             // match, équipe… (facultatif)
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_logs');
    }
};
