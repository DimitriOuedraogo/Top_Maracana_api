<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchGoal;
use App\Models\MatchResult;
use App\Models\Team;
use App\Models\User;
use App\Support\MatchPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BackfillMatchGoalsTest extends TestCase
{
    use RefreshDatabase;

    private function match(string $name, array $recorded, array $goals = [0, 0]): GameMatch
    {
        static $i = 0;
        $i++;
        $orga = User::forceCreate(['name' => "o$i", 'email' => "o$i@test.com", 'password' => Hash::make('x'), 'role' => 'organizer']);
        $competition = Competition::create(['organizer_id' => $orga->id, 'name' => $name, 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 3, 'status' => 'ongoing']);
        [$home, $away] = collect([1, 2])->map(fn ($n) => Team::create(['manager_id' => $orga->id, 'name' => "$name $n"]))->all();

        $match = GameMatch::create(['competition_id' => $competition->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
            'match_date' => '2026-11-01', 'week_number' => 1, 'day_of_week' => 0, 'match_time' => '16:00',
            'round_type' => 'group', 'status' => 'played']);
        MatchResult::create(['match_id' => $match->id, 'home_score' => $recorded[0], 'away_score' => $recorded[1]]);
        foreach ([[$home->id, $goals[0]], [$away->id, $goals[1]]] as [$teamId, $n]) {
            for ($k = 0; $k < $n; $k++) {
                MatchGoal::create(['match_id' => $match->id, 'team_id' => $teamId, 'minute' => 10]);
            }
        }

        return $match;
    }

    public function test_diagnostic_puis_creation_des_buts_non_attribues(): void
    {
        $saisi = $this->match('Saisi sans buts', [2, 1]);            // 2-1 saisi, aucun but
        $partiel = $this->match('Partiel', [3, 0], [1, 0]);          // 3-0 saisi, 1 but enregistré
        $ok = $this->match('Cohérent', [1, 1], [1, 1]);

        // Diagnostic : rien n'est créé
        $this->artisan('matches:backfill-goals')
            ->expectsOutputToContain('Diagnostic seulement : 5 but(s) non attribué(s) à créer.')
            ->assertSuccessful();
        $this->assertSame(['home' => 0, 'away' => 0], MatchPresenter::score($saisi->fresh()));

        // Application : le score des buts rejoint le score saisi
        $this->artisan('matches:backfill-goals', ['--apply' => true])
            ->expectsOutputToContain('Buts non attribués créés : 5.')
            ->assertSuccessful();
        $this->assertSame(['home' => 2, 'away' => 1], MatchPresenter::score($saisi->fresh()));
        $this->assertSame(['home' => 3, 'away' => 0], MatchPresenter::score($partiel->fresh()));
        $this->assertSame(['home' => 1, 'away' => 1], MatchPresenter::score($ok->fresh()));
        $this->assertSame(3, MatchGoal::where('match_id', $saisi->id)->whereNull('player_id')->whereNull('minute')->count());

        // Relancée : plus rien à faire
        $this->artisan('matches:backfill-goals', ['--apply' => true])
            ->expectsOutputToContain('rien à faire')
            ->assertSuccessful();
    }

    public function test_plus_de_buts_que_le_score_signale_sans_rien_supprimer(): void
    {
        $match = $this->match('Incohérent', [1, 0], [2, 0]);

        $this->artisan('matches:backfill-goals', ['--apply' => true])
            ->expectsOutputToContain('1 match(s) à examiner à la main (non modifiés).')
            ->assertFailed();
        $this->assertSame(2, MatchGoal::where('match_id', $match->id)->count());
    }
}
