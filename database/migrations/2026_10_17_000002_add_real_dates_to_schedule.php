<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const ROUNDS = ['group', 'round_of_16', 'quarter', 'semi', 'final'];
    private const OLD_ROUNDS = ['group', 'quarter', 'semi', 'final'];

    public function up(): void
    {
        // 1. Date réelle de chaque match
        Schema::table('matches', function (Blueprint $table) {
            $table->date('match_date')->nullable()->after('away_team_id');
        });

        // Matchs existants : semaine N + jour → date, à partir de la date de début de la compétition
        DB::table('matches')
            ->join('competitions', 'competitions.id', '=', 'matches.competition_id')
            ->whereNull('matches.match_date')
            ->select('matches.id', 'matches.week_number', 'matches.day_of_week', 'competitions.start_date')
            ->orderBy('matches.id')
            ->chunk(200, function ($matches) {
                foreach ($matches as $match) {
                    $weekStart = CarbonImmutable::parse($match->start_date)->addWeeks(max(0, $match->week_number - 1));
                    $offset = ($match->day_of_week - $weekStart->dayOfWeek + 7) % 7;

                    DB::table('matches')->where('id', $match->id)
                        ->update(['match_date' => $weekStart->addDays($offset)->toDateString()]);
                }
            });

        // 2. Huitièmes de finale (32 équipes)
        $this->setRoundTypes(self::ROUNDS);

        // 3. Date de fin calculée par le backend : plus obligatoire à la saisie
        Schema::table('competitions', function (Blueprint $table) {
            $table->date('end_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('competitions')->whereNull('end_date')->update(['end_date' => DB::raw('start_date')]);
        Schema::table('competitions', function (Blueprint $table) {
            $table->date('end_date')->nullable(false)->change();
        });

        $this->setRoundTypes(self::OLD_ROUNDS);

        Schema::table('matches', function (Blueprint $table) {
            $table->dropColumn('match_date');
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
