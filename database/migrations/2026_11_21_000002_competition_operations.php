<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Décisions de l'équipe Top Maracana sur les tournois et les matchs :
 * Maracana suspendu, match reporté / perdu par forfait (3-0) / annulé (statut cancelled), avec leur motif.
 */
return new class extends Migration {
    private const STATUSES = ['scheduled', 'ongoing', 'played', 'postponed', 'cancelled'];
    private const OLD_STATUSES = ['scheduled', 'ongoing', 'played', 'postponed'];

    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason')->nullable();
        });

        Schema::table('matches', function (Blueprint $table) {
            // Équipe déclarée gagnante par forfait (score 3-0) ; null pour un match joué normalement
            $table->foreignUuid('forfeit_winner_id')->nullable()->constrained('teams')->nullOnDelete();
            // Motif d'un report, d'une annulation ou d'un forfait
            $table->string('status_reason')->nullable();
        });

        $this->setStatuses(self::STATUSES);
    }

    public function down(): void
    {
        DB::table('matches')->where('status', 'cancelled')->update(['status' => 'postponed']);
        $this->setStatuses(self::OLD_STATUSES);

        Schema::table('matches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('forfeit_winner_id');
            $table->dropColumn('status_reason');
        });

        Schema::table('competitions', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'suspended_reason']);
        });
    }

    private function setStatuses(array $statuses): void
    {
        $list = "'" . implode("','", $statuses) . "'";

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE matches DROP CONSTRAINT IF EXISTS matches_status_check');
            DB::statement("ALTER TABLE matches ADD CONSTRAINT matches_status_check CHECK (status IN ($list))");
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE matches MODIFY COLUMN status ENUM($list) NOT NULL DEFAULT 'scheduled'");
        }
    }
};
