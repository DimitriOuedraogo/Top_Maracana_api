<?php

namespace Tests\Feature;

use App\Filament\Resources\Competitions\Pages\ViewCompetition;
use App\Filament\Resources\Competitions\RelationManagers\MatchesRelationManager;
use App\Models\AdminAction;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\Admin\CompetitionOperations;
use App\Services\FcmService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\FakesSms;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Décisions de l'équipe Top Maracana : suspendre un Maracana, reporter / reprogrammer, forfait, annuler,
 * écrire aux participants. Effets sur l'API, le classement, la phase finale et les notifications.
 */
class AdminOperationsTest extends TestCase
{
    use RefreshDatabase, FakesSms;

    private User $admin;
    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-10-17 10:00:00');
        $this->fakeSms();
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->organizer = $this->user('orga@test.com', 'organizer', '+22670000001');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $datetime): void
    {
        Carbon::setTestNow($datetime);
        CarbonImmutable::setTestNow($datetime);
    }

    private function user(string $email, string $role, ?string $phone = null): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'phone' => $phone, 'password' => Hash::make('password'), 'role' => $role]);
    }

    private function as(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function ops(): CompetitionOperations
    {
        return app(CompetitionOperations::class);
    }

    /** Maracana lancé : équipes de 3 inscrits, sam + dim, 16h et 18h */
    private function launched(int $teamCount): Competition
    {
        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Maracana de Ouaga', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => $teamCount, 'players_per_team' => 3, 'matches_per_day' => 2, 'status' => 'registration_open']);
        $competition->days()->create(['day_of_week' => 6]);
        $competition->days()->create(['day_of_week' => 0]);
        $competition->timeSlots()->create(['start_time' => '16:00', 'end_time' => '17:30']);
        $competition->timeSlots()->create(['start_time' => '18:00', 'end_time' => '19:30']);

        for ($i = 1; $i <= $teamCount; $i++) {
            $team = Team::create(['manager_id' => $this->user("manager$i@test.com", 'team_manager', '+2267100000' . $i)->id, 'name' => "Équipe $i"]);
            $team->players()->create(['full_name' => "Gardien $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);
            $team->players()->create(['full_name' => "Avant $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
            $registration = Registration::create(['competition_id' => $competition->id, 'team_id' => $team->id, 'status' => 'pending']);
            $registration->players()->attach($team->players()->pluck('id'));
            $this->patchJson("/api/v1/registrations/{$registration->id}/approve", [], $this->as($this->organizer))->assertOk();
        }

        return $competition->fresh();
    }

    private function groupMatches(Competition $competition)
    {
        return GameMatch::where('competition_id', $competition->id)->where('round_type', 'group')->orderBy('match_date')->orderBy('match_time')->get();
    }

    /** Résultat saisi d'un coup par l'organisateur (le domicile gagne 1-0) */
    private function playByOrganizer(GameMatch $match)
    {
        $this->at($match->match_date->toDateString() . ' 20:00:00');

        return $this->putJson("/api/v1/matches/{$match->id}/result", ['home_score' => 1, 'away_score' => 0, 'goals' => [['team_id' => $match->home_team_id]]], $this->as($this->organizer));
    }

    // ── Suspension d'un Maracana ──────────────────────────────

    public function test_maracana_suspendu_bloque_l_api_puis_reprend(): void
    {
        $competition = $this->launched(4);
        $match = $this->groupMatches($competition)->first();

        $this->ops()->suspendCompetition($this->admin, $competition, 'Litige sur le terrain');

        $suspended = fn ($response) => $response->assertStatus(422)->assertJsonPath('code', 'competition_suspended')
            ->assertJsonPath('message', 'Ce Maracana est suspendu par l\'équipe Top Maracana (Litige sur le terrain). Aucune action n\'est possible pour l\'instant.');

        $suspended($this->playByOrganizer($match));
        $suspended($this->postJson("/api/v1/matches/{$match->id}/start", [], $this->as($this->organizer)));
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()
            ->assertJsonPath('competition.suspended_reason', 'Litige sur le terrain')
            ->assertJsonPath('competition.suspended_at', fn ($d) => $d !== null);

        // Organisateur + 4 capitaines prévenus
        $this->assertSame(5, AppNotification::where('type', 'competition_suspended')->count());

        $this->ops()->resumeCompetition($this->admin, $competition->fresh());
        $this->playByOrganizer($match)->assertOk();
        $this->assertSame(5, AppNotification::where('type', 'competition_resumed')->count());
        $this->assertSame(['competition_suspended', 'competition_resumed'], AdminAction::orderBy('id')->pluck('action')->all());
    }

    // ── Report et reprogrammation ─────────────────────────────

    public function test_report_sans_date_puis_reprogrammation_par_l_organisateur(): void
    {
        $match = $this->groupMatches($this->launched(4))->first();

        $this->ops()->postpone($this->admin, $match, 'Terrain inondé');
        $this->assertSame(['postponed', 'Terrain inondé'], [$match->fresh()->status, $match->fresh()->status_reason]);
        $this->getJson("/api/v1/matches/{$match->id}")->assertJsonPath('match.status', 'postponed')->assertJsonPath('match.status_reason', 'Terrain inondé');
        $this->assertSame(3, AppNotification::where('type', 'match_postponed')->count()); // 2 capitaines + organisateur

        // L'organisateur ne peut pas saisir le résultat d'un match reporté…
        $this->putJson("/api/v1/matches/{$match->id}/result", ['home_score' => 0, 'away_score' => 0], $this->as($this->organizer))->assertStatus(422);
        // … mais peut le reprogrammer, pas dans le passé
        $this->patchJson("/api/v1/matches/{$match->id}/schedule", ['match_date' => '2026-10-01', 'match_time' => '16:00'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.match_date.0', 'La nouvelle date ne peut pas être passée.');
        $this->patchJson("/api/v1/matches/{$match->id}/schedule", ['match_date' => '2026-12-12', 'match_time' => '18:00'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('match.status', 'scheduled')->assertJsonPath('match.match_date', '2026-12-12');

        $match->refresh();
        $this->assertSame(['scheduled', '18:00', 6], [$match->status, substr($match->match_time, 0, 5), $match->day_of_week]);
        $this->assertSame(3, AppNotification::where('type', 'match_rescheduled')->count());

        // Un match programmé ne se « reprogramme » pas depuis l'app
        $this->patchJson("/api/v1/matches/{$match->id}/schedule", ['match_date' => '2026-12-19', 'match_time' => '18:00'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.status.0', 'Seul un match reporté peut être reprogrammé.');
    }

    public function test_report_avec_nouvelle_date_et_actions_dans_le_tableau_de_bord(): void
    {
        $competition = $this->launched(4);
        $match = $this->groupMatches($competition)->first();
        $this->actingAs($this->admin, 'web');

        Livewire::test(MatchesRelationManager::class, ['ownerRecord' => $competition, 'pageClass' => ViewCompetition::class])
            ->callTableAction('postpone', $match, data: ['reason' => 'Pluie', 'date' => '2026-11-21', 'time' => '18:00'])
            ->assertNotified('Match reporté.');

        $this->assertSame(['scheduled', '2026-11-21', 'Pluie'], [$match->fresh()->status, $match->fresh()->match_date->toDateString(), $match->fresh()->status_reason]);
        $this->assertSame('match_postponed', AdminAction::sole()->action);
        $this->assertSame('Équipe 1 – Équipe 2', AdminAction::sole()->subject_label);
    }

    // ── Forfait et annulation ─────────────────────────────────

    public function test_forfait_en_poule_compte_3_0_et_bloque_l_organisateur(): void
    {
        $match = $this->groupMatches($this->launched(4))->first();

        $this->ops()->forfeit($this->admin, $match, $match->away_team_id, 'Équipe absente');

        $match->refresh();
        $this->assertSame(['played', $match->away_team_id], [$match->status, $match->forfeit_winner_id]);
        $this->getJson("/api/v1/matches/{$match->id}")->assertJsonPath('match.score', ['home' => 0, 'away' => 3]);
        $standing = DB::table('group_team')->where('team_id', $match->away_team_id)->first();
        $this->assertSame([1, 1, 3, 3], [$standing->played, $standing->win, $standing->goals_for, $standing->points]);

        $this->postJson("/api/v1/matches/{$match->id}/events", ['type' => 'goal', 'team_id' => $match->home_team_id], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('code', 'match_forfeited');
        $this->assertSame(3, AppNotification::where('type', 'match_forfeit')->count());
    }

    public function test_annulation_en_poule_ouvre_la_phase_finale_mais_pas_en_phase_finale(): void
    {
        $competition = $this->launched(8);
        $matches = $this->groupMatches($competition);
        $last = $matches->pop();
        foreach ($matches as $match) {
            $this->playByOrganizer($match)->assertOk();
        }

        // Le dernier match de poule est annulé : la phase de groupes est terminée
        $this->assertSame('semi', $this->ops()->cancel($this->admin, $last, 'Équipes absentes'));
        $this->assertSame('cancelled', $last->fresh()->status);
        $this->assertSame(2, GameMatch::where('competition_id', $competition->id)->where('round_type', 'semi')->count());

        $semi = GameMatch::where('competition_id', $competition->id)->where('round_type', 'semi')->first();
        $this->assertThrows(fn () => $this->ops()->cancel($this->admin, $semi, 'x'), ValidationException::class);
    }

    public function test_forfait_en_phase_finale_qualifie_l_equipe_et_abandon_d_un_match_en_cours(): void
    {
        $competition = $this->launched(8);
        foreach ($this->groupMatches($competition) as $match) {
            $this->playByOrganizer($match)->assertOk();
        }
        [$semi1, $semi2] = GameMatch::where('competition_id', $competition->id)->where('round_type', 'semi')->orderBy('match_time')->get()->all();

        $this->ops()->forfeit($this->admin, $semi1, $semi1->away_team_id, 'Bagarre');

        // Match en cours arrêté (abandon) : forfait, la finale est créée avec les deux qualifiés
        $this->at($semi2->match_date->toDateString() . ' ' . substr($semi2->match_time, 0, 5) . ':00');
        $this->postJson("/api/v1/matches/{$semi2->id}/start", [], $this->as($this->organizer))->assertOk();
        $this->assertSame('final', $this->ops()->forfeit($this->admin, $semi2->fresh(), $semi2->home_team_id, 'Orage, match arrêté'));

        $final = GameMatch::where('competition_id', $competition->id)->where('round_type', 'final')->sole();
        $this->assertEqualsCanonicalizing([$semi1->away_team_id, $semi2->home_team_id], [$final->home_team_id, $final->away_team_id]);
    }

    // ── Message aux participants ──────────────────────────────

    public function test_message_aux_participants_par_notification_et_sms(): void
    {
        $competition = $this->launched(4);
        $this->actingAs($this->admin, 'web');

        Livewire::test(ViewCompetition::class, ['record' => $competition->getRouteKey()])
            ->callAction('message', data: ['title' => 'Terrain inondé', 'body' => 'Matchs de samedi reportés.', 'sms' => true])
            ->assertNotified('Message envoyé aux participants.');

        $this->assertSame(5, AppNotification::where('type', 'admin_message')->count()); // organisateur + 4 capitaines
        $this->assertSmsCount(5);
        $this->assertSame('Maracana - Terrain inondé : Matchs de samedi reportés.', $this->sms[0][1]);
        $this->assertSame(['title' => 'Terrain inondé', 'recipients' => 5, 'sms' => true], AdminAction::sole()->details);
    }
}
