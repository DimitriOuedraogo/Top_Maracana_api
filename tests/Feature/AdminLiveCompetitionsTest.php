<?php

namespace Tests\Feature;

use App\Filament\Pages\LiveCompetitions;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchGoal;
use App\Models\Team;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/** Page « Matchs du jour » (version 1 : résultats à saisir) / « Maracanas en direct » (version 2 : score et minute) */
class AdminLiveCompetitionsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_maracanas_en_cours_avec_matchs_du_jour_et_prochain_match(): void
    {
        Carbon::setTestNow('2026-11-21 16:20:00');
        CarbonImmutable::setTestNow('2026-11-21 16:20:00');
        $admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer']);
        $home = Team::create(['manager_id' => $organizer->id, 'name' => 'Les Lions']);
        $away = Team::create(['manager_id' => $organizer->id, 'name' => 'Les Aigles']);
        $match = fn (Competition $c, array $a) => GameMatch::create($a + ['competition_id' => $c->id, 'home_team_id' => $home->id, 'away_team_id' => $away->id,
            'match_date' => '2026-11-21', 'match_time' => '16:00', 'week_number' => 1, 'day_of_week' => 6, 'round_type' => 'group', 'status' => 'scheduled']);

        $ongoing = Competition::create(['organizer_id' => $organizer->id, 'name' => 'Coupe du Kadiogo', 'location' => 'Ouaga', 'start_date' => '2026-11-01',
            'max_teams' => 8, 'players_per_team' => 5, 'status' => 'ongoing']);
        $live = $match($ongoing, ['status' => 'ongoing', 'started_at' => now()->subMinutes(20)]);
        MatchGoal::create(['match_id' => $live->id, 'team_id' => $home->id, 'minute' => 5]);
        $match($ongoing, ['match_date' => '2026-11-28', 'match_time' => '18:00']);
        $quiet = Competition::create(['organizer_id' => $organizer->id, 'name' => 'Tournoi calme', 'location' => 'Bobo', 'start_date' => '2026-11-01',
            'max_teams' => 8, 'players_per_team' => 5, 'status' => 'ongoing']);
        Competition::create(['organizer_id' => $organizer->id, 'name' => 'Pas commencé', 'location' => 'Bobo', 'start_date' => '2026-12-01',
            'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'web');

        // Version 1 de l'app (par défaut) : « Matchs du jour », badge = résultats à saisir
        $late = $match($ongoing, ['match_date' => '2026-11-20', 'match_time' => '18:00']); // hier, pas de résultat
        $this->get('/admin/matchs-du-jour')->assertOk()->assertSee('Matchs du jour');
        Livewire::test(LiveCompetitions::class)
            ->assertSeeInOrder(['Coupe du Kadiogo', '1 RÉSULTAT À SAISIR', '20/11', 'RÉSULTAT À SAISIR', 'Tournoi calme'])
            ->assertDontSee('1 EN DIRECT');
        $this->assertSame('1', LiveCompetitions::getNavigationBadge());
        $late->delete();

        // Version 2 : matchs en direct
        config(['admin.live_mode' => true]);
        Livewire::test(LiveCompetitions::class)
            ->assertSeeInOrder(['Coupe du Kadiogo', '1 EN DIRECT', 'Les Lions', '1 - 0', 'Les Aigles', "EN DIRECT · 21'", 'PROCHAIN MATCH', 'Tournoi calme', 'Pas de match aujourd'])
            ->assertDontSee('Pas commencé');
        $this->assertSame('1', LiveCompetitions::getNavigationBadge());
    }
}
