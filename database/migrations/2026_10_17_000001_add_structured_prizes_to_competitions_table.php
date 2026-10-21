<?php

use App\Support\PrizeDescription;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table) {
            $table->json('prizes')->nullable()->after('prize_description');
            $table->text('prize_notes')->nullable()->after('prizes');
        });

        // Conversion des prize_description existantes avec le même parseur que l'API.
        // TODO: la colonne prize_description est conservée (et laissée intacte ici) pour les
        // anciennes versions de l'app ; la supprimer quand toutes les apps seront à jour.
        DB::table('competitions')
            ->whereNotNull('prize_description')
            ->orderBy('id')
            ->chunkById(100, function ($competitions) {
                foreach ($competitions as $competition) {
                    $parsed = PrizeDescription::parse($competition->prize_description);

                    DB::table('competitions')->where('id', $competition->id)->update([
                        'prizes'      => json_encode($parsed['prizes'], JSON_UNESCAPED_UNICODE),
                        'prize_notes' => $parsed['prize_notes'],
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('competitions', function (Blueprint $table) {
            $table->dropColumn(['prizes', 'prize_notes']);
        });
    }
};
