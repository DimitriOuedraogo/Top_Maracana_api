<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centre de match : match en cours (started_at), but non attribué ou contre son camp,
 * équipe de chaque événement, traçabilité des corrections.
 */
return new class extends Migration {
    private const STATUSES = ['scheduled', 'ongoing', 'played', 'postponed'];
    private const OLD_STATUSES = ['scheduled', 'played', 'postponed'];

    public function up(): void
    {
        $this->setStatuses(self::STATUSES);

        Schema::table('matches', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable()->after('status');
        });

        // Buts : l'équipe à qui le but compte ; joueur facultatif (but non attribué) ; contre son camp
        Schema::table('match_goals', function (Blueprint $table) {
            $table->foreignUuid('team_id')->nullable()->after('match_id')->constrained('teams')->onDelete('cascade');
            $table->boolean('own_goal')->default(false)->after('player_id');
        });
        Schema::table('match_goals', function (Blueprint $table) {
            $table->uuid('player_id')->nullable()->change();
        });

        // Cartons : l'équipe du joueur sanctionné
        Schema::table('match_cards', function (Blueprint $table) {
            $table->foreignUuid('team_id')->nullable()->after('match_id')->constrained('teams')->onDelete('cascade');
        });

        // Événements existants : l'équipe est celle du joueur (aucun contre son camp avant cette migration)
        foreach (['match_goals', 'match_cards'] as $events) {
            DB::table($events)->whereNull('team_id')->update([
                'team_id' => DB::raw("(SELECT players.team_id FROM players WHERE players.id = {$events}.player_id)"),
            ]);
        }

        Schema::create('match_corrections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('match_id')->constrained('matches')->onDelete('cascade');
            $table->foreignUuid('user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->string('action');           // event_added | event_removed
            $table->json('event');              // l'événement ajouté ou supprimé
            $table->json('score_before');       // { home, away }
            $table->json('score_after');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_corrections');

        Schema::table('match_cards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('team_id');
        });

        DB::table('match_goals')->whereNull('player_id')->delete();
        Schema::table('match_goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('team_id');
            $table->dropColumn('own_goal');
        });
        Schema::table('match_goals', function (Blueprint $table) {
            $table->uuid('player_id')->nullable(false)->change();
        });

        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn('started_at');
        });

        DB::table('matches')->where('status', 'ongoing')->update(['status' => 'scheduled']);
        $this->setStatuses(self::OLD_STATUSES);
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
