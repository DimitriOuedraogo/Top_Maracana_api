<?php

namespace Tests\Feature;

use App\Filament\Resources\Competitions\Pages\ViewCompetition;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Group;
use App\Models\MatchCorrection;
use App\Models\MatchGoal;
use App\Models\MatchResult;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\Admin\CompetitionOverview;
use App\Services\Admin\Timeline;
use App\Services\FcmService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Fiche Maracana « comme dans l'app » (palmarès, statistiques, classements, phase finale, infos) et historique.
 */
class AdminCompetitionSheetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Competition $competition;
    /** @var list<Team> */
    private array $teams = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer']);

        $this->competition = Competition::create(['organizer_id' => $organizer->id, 'name' => 'Faso Coupe', 'location' => 'Terrain de Somgandé',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'finished', 'registration_fee' => 10000,
            'prizes' => [['type' => 'rank', 'rank' => 1, 'amount' => 200000, 'item' => 'Trophée'], ['type' => 'rank', 'rank' => 2, 'amount' => 100000]]]);

        $group = Group::create(['competition_id' => $this->competition->id, 'name' => 'A']);
        foreach (['Union de Wemtenga', 'Avenir de Somgandé', 'Horoya de Larlé', 'Réal de Ouidi'] as $i => $name) {
            $team = Team::create(['manager_id' => $organizer->id, 'name' => $name]);
            $this->teams[] = $team;
            Registration::create(['competition_id' => $this->competition->id, 'team_id' => $team->id, 'status' => 'approved']);
            $group->teams()->attach($team->id, ['played' => 3, 'win' => 3 - $i, 'draws' => 0, 'losses' => $i, 'goals_for' => 9 - $i * 2,
                'goals_against' => 2 + $i, 'goal_difference' => 7 - $i * 3, 'points' => (3 - $i) * 3]);
        }

        [$a, $b] = $this->teams;
        $final = GameMatch::create(['competition_id' => $this->competition->id, 'home_team_id' => $a->id, 'away_team_id' => $b->id,
            'match_date' => '2026-11-28', 'match_time' => '16:00', 'week_number' => 4, 'day_of_week' => 6, 'round_type' => 'final', 'status' => 'played']);
        foreach (range(1, 3) as $minute) {
            MatchGoal::create(['match_id' => $final->id, 'team_id' => $b->id, 'minute' => $minute]);
        }
        MatchResult::create(['match_id' => $final->id, 'home_score' => 0, 'away_score' => 3]);
        $this->competition->forceFill(['winner_id' => $b->id])->save();
        MatchCorrection::create(['match_id' => $final->id, 'user_id' => $organizer->id, 'action' => 'result_replaced', 'event' => [],
            'score_before' => ['home' => 1, 'away' => 3], 'score_after' => ['home' => 0, 'away' => 3]]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin, 'web');
    }

    public function test_palmares_avec_les_recompenses_prevues(): void
    {
        $honours = app(CompetitionOverview::class)->honours($this->competition->fresh());

        $this->assertSame(['Vainqueur', 'Avenir de Somgandé', '200 000 FCFA + Trophée'], [$honours[0]['title'], $honours[0]['name'], $honours[0]['prize']]);
        $this->assertSame(['Finaliste', 'Union de Wemtenga', '100 000 FCFA'], [$honours[1]['title'], $honours[1]['name'], $honours[1]['prize']]);
    }

    public function test_statistiques_classements_et_tableau(): void
    {
        $overview = app(CompetitionOverview::class);

        $stats = $overview->statistics($this->competition);
        $this->assertSame([1, 3, '3,0', 0, 0, 0], array_column($stats['tiles'], 'value'));
        $this->assertSame('Avenir de Somgandé', $stats['attack']['team']->name);
        $this->assertSame('Union de Wemtenga 0 - 3 Avenir de Somgandé', $stats['biggest']);

        $standings = $overview->standings($this->competition);
        $this->assertSame(['Union de Wemtenga', 'Avenir de Somgandé', 'Horoya de Larlé', 'Réal de Ouidi'], $standings[0]['teams']->pluck('name')->all());

        $bracket = $overview->bracket($this->competition);
        $this->assertSame('FINALE', $bracket[0]['label']);
        $this->assertSame(['away', ['home' => 0, 'away' => 3]], [$bracket[0]['matches'][0]['winner'], $bracket[0]['matches'][0]['score']]);
    }

    public function test_la_fiche_affiche_chaque_onglet(): void
    {
        $this->get("/admin/competitions/{$this->competition->id}")->assertOk()
            ->assertSee('Palmarès')->assertSee('200 000 FCFA + Trophée')->assertSee('Buts par match');

        Livewire::test(ViewCompetition::class, ['record' => $this->competition->getRouteKey()])
            ->assertSee('Faso Coupe')->assertSee('TERMINÉ')->assertSee('Terrain de Somgandé')->assertSee('/ 8 équipes')
            ->assertSee('Groupe A')->assertSee('Réal de Ouidi')
            ->assertSee('FINALE')
            ->assertSee('Maracana créé par Orga')
            ->assertSee('Résultat corrigé par Orga : Union de Wemtenga vs Avenir de Somgandé (1-3 → 0-3)');
    }

    public function test_historique_d_un_maracana_et_d_une_equipe(): void
    {
        AdminAction::create(['admin_id' => $this->admin->id, 'action' => 'competition_verified', 'subject_type' => $this->competition->getMorphClass(),
            'subject_id' => $this->competition->id, 'subject_label' => 'Faso Coupe']);

        $events = app(Timeline::class)->competition($this->competition)->pluck('text');
        $this->assertTrue($events->contains('Maracana créé par Orga'));
        $this->assertTrue($events->contains('Match terminé : Union de Wemtenga 0-3 Avenir de Somgandé'));
        $this->assertTrue($events->contains('Admin · Compétition vérifiée : Faso Coupe (Admin)'));

        $teamEvents = app(Timeline::class)->team($this->teams[1])->pluck('text');
        $this->assertTrue($teamEvents->contains('Vainqueur de Faso Coupe'));
        $this->assertTrue($teamEvents->contains('Inscription à Faso Coupe'));

        $this->get("/admin/equipes/{$this->teams[1]->id}")->assertOk()->assertSee('Historique');
    }
}
