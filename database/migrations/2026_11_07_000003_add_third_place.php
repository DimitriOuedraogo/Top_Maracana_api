<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Petite finale : option de la compétition, 3e du tournoi et nouveau tour third_place.
 */
return new class extends Migration {
    private const ROUNDS = ['group', 'round_of_16', 'quarter', 'semi', 'third_place', 'final'];
    private const OLD_ROUNDS = ['group', 'round_of_16', 'quarter', 'semi', 'final'];

    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table) {
            $table->boolean('has_third_place')->default(false);
            $table->foreignUuid('third_place_id')->nullable()->constrained('teams')->nullOnDelete();
        });

        $this->setRoundTypes(self::ROUNDS);
    }

    public function down(): void
    {
        DB::table('matches')->where('round_type', 'third_place')->delete();
        $this->setRoundTypes(self::OLD_ROUNDS);

        Schema::table('competitions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('third_place_id');
            $table->dropColumn('has_third_place');
        });
    }

    private function setRoundTypes(array $rounds): void
    {
        $list = "'" . implode("','", $rounds) . "'";

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE matches DROP CONSTRAINT IF EXISTS matches_round_type_check');
            DB::statement("ALTER TABLE matches ADD CONSTRAINT matches_round_type_check CHECK (round_type IN ($list))");
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE matches MODIFY COLUMN round_type ENUM($list) NOT NULL DEFAULT 'group'");
        }
    }
};
