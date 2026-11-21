<?php

namespace Tests\Feature;

use App\Filament\Resources\Organizers\Pages\ListOrganizers;
use App\Filament\Resources\Organizers\Pages\ViewOrganizer;
use App\Filament\Resources\Teams\Pages\ListTeams;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Filament\Resources\Teams\RelationManagers\PlayersRelationManager;
use App\Filament\Resources\Teams\RelationManagers\RegistrationsRelationManager;
use App\Filament\Resources\Teams\Widgets\TeamMatchesTable;
use App\Filament\Resources\Teams\Widgets\TeamScorersTable;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\MatchGoal;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Models\UserSanction;
use App\Services\Admin\OrganizerStats;
use App\Services\Admin\TeamStats;
use App\Services\FcmService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Comptes séparés (organisateurs, équipes), fiche équipe complète, indice de confiance, sanctions graduées.
 */
class AdminAccountsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $organizer;
    private User $captain;
    private Team $team;
    private Team $rival;
    private Competition $competition;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-21 10:00:00');
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));

        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'organizer']);
        $this->captain = User::forceCreate(['name' => 'Capitaine Awa', 'phone' => '+22670000002', 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'team_manager']);
        $this->team = Team::create(['manager_id' => $this->captain->id, 'name' => 'Les Lions']);
        $this->rival = Team::create(['manager_id' => $this->organizer->id, 'name' => 'Les Aigles']);
        $this->competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Faso Coupe', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'finished']);
        $this->competition->forceFill(['winner_id' => $this->team->id])->save();
        Registration::create(['competition_id' => $this->competition->id, 'team_id' => $this->team->id, 'status' => 'approved']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin, 'web');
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

    private function match(array $attributes): GameMatch
    {
        return GameMatch::create($attributes + ['competition_id' => $this->competition->id, 'home_team_id' => $this->team->id, 'away_team_id' => $this->rival->id,
            'match_date' => '2026-11-07', 'match_time' => '16:00', 'week_number' => 1, 'day_of_week' => 6, 'round_type' => 'group', 'status' => 'played']);
    }

    private function goals(GameMatch $match, string $teamId, int $count, ?string $playerId = null): void
    {
        foreach (range(1, $count) as $i) {
            MatchGoal::create(['match_id' => $match->id, 'team_id' => $teamId, 'player_id' => $playerId, 'minute' => $i]);
        }
    }

    // ── Comptes séparés ───────────────────────────────────────

    public function test_organisateurs_et_equipes_dans_des_listes_separees(): void
    {
        Livewire::test(ListOrganizers::class)->assertCanSeeTableRecords([$this->organizer])->assertCanNotSeeTableRecords([$this->captain, $this->admin]);
        Livewire::test(ListTeams::class)->assertCanSeeTableRecords([$this->team, $this->rival])->assertSee('Capitaine Awa')->assertSee('+226 70 00 00 02');

        foreach (['/admin/organisateurs', "/admin/organisateurs/{$this->organizer->id}", '/admin/equipes', "/admin/equipes/{$this->team->id}"] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_filtres_oui_non_des_listes(): void
    {
        $this->captain->forceFill(['blocked_at' => now()])->save();

        Livewire::test(\App\Filament\Resources\Users\Pages\ListUsers::class)
            ->filterTable('blocked', true)->assertCanSeeTableRecords([$this->captain])->assertCanNotSeeTableRecords([$this->organizer])
            ->filterTable('blocked', false)->assertCanSeeTableRecords([$this->organizer])->assertCanNotSeeTableRecords([$this->captain]);

        $hidden = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Masqué', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open']);
        $hidden->forceFill(['hidden_at' => now()])->save();
        Livewire::test(\App\Filament\Resources\Competitions\Pages\ListCompetitions::class)
            ->filterTable('hidden', true)->assertCanSeeTableRecords([$hidden])->assertCanNotSeeTableRecords([$this->competition]);
    }

    // ── Fiche équipe ──────────────────────────────────────────

    public function test_fiche_equipe_joueurs_competitions_matchs_buteurs_et_statistiques(): void
    {
        $striker = $this->team->players()->create(['full_name' => 'Awa Buteuse', 'birth_date' => '2001-01-01', 'is_goalkeeper' => false]);
        $former = $this->team->players()->create(['full_name' => 'Ancien Joueur', 'birth_date' => '1999-01-01', 'is_goalkeeper' => false]);

        $won = $this->match(['match_date' => '2026-11-07', 'round_type' => 'group']);
        $this->goals($won, $this->team->id, 2, $striker->id);
        $this->goals($won, $this->rival->id, 1);
        $lost = $this->match(['match_date' => '2026-11-14', 'round_type' => 'semi', 'home_team_id' => $this->rival->id, 'away_team_id' => $this->team->id]);
        $this->goals($lost, $this->rival->id, 3);
        $this->goals($lost, $this->team->id, 1, $former->id);
        $upcoming = $this->match(['match_date' => '2026-11-28', 'status' => 'scheduled', 'round_type' => 'final']);
        MatchCard::create(['match_id' => $won->id, 'team_id' => $this->team->id, 'player_id' => $striker->id, 'card_type' => 'yellow', 'minute' => 10]);
        $former->delete(); // retiré de l'effectif

        $this->assertSame(
            ['played' => 2, 'won' => 1, 'drawn' => 0, 'lost' => 1, 'goals_for' => 3, 'goals_against' => 4, 'yellow' => 1, 'red' => 0, 'competitions' => 1, 'titles' => 1],
            app(TeamStats::class)->summary($this->team)
        );
        $this->assertSame('🏆 Vainqueur', app(TeamStats::class)->journey($this->team, $this->competition));

        Livewire::test(ViewTeam::class, ['record' => $this->team->getRouteKey()])->assertOk()->assertSee('Capitaine Awa');
        Livewire::test(PlayersRelationManager::class, ['ownerRecord' => $this->team, 'pageClass' => ViewTeam::class])
            ->assertCanSeeTableRecords([$striker, $former])->assertSee('ANCIEN');
        Livewire::test(RegistrationsRelationManager::class, ['ownerRecord' => $this->team, 'pageClass' => ViewTeam::class])
            ->assertSee('Faso Coupe')->assertSee('🏆 Vainqueur');
        Livewire::test(TeamMatchesTable::class, ['record' => $this->team])
            ->assertCanSeeTableRecords([$won, $lost, $upcoming])->assertSee('2 - 1')->assertSee('1 - 3')
            ->filterTable('when', 'upcoming')->assertCanSeeTableRecords([$upcoming])->assertCanNotSeeTableRecords([$won, $lost]);
        Livewire::test(TeamScorersTable::class, ['record' => $this->team])
            ->assertCanSeeTableRecords([$striker, $former], inOrder: true)->assertSee('Ancien joueur');
    }

    // ── Indice de confiance ───────────────────────────────────

    public function test_indice_de_confiance_d_un_organisateur(): void
    {
        $this->assertSame(['good', 'Fiable'], array_values(array_intersect_key(app(OrganizerStats::class)->summary($this->organizer), array_flip(['level', 'label']))));

        // Tournoi abandonné : inscriptions encore ouvertes 30 jours après le début
        Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Oublié', 'location' => 'Ouaga',
            'start_date' => '2026-09-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open']);
        $stats = app(OrganizerStats::class)->summary($this->organizer);
        $this->assertSame([1, 'watch'], [$stats['abandoned'], $stats['level']]);

        $newcomer = User::forceCreate(['name' => 'Nouveau', 'phone' => '+22670000009', 'role' => 'organizer']);
        $this->assertSame('Nouveau : aucun tournoi terminé', app(OrganizerStats::class)->summary($newcomer)['label']);

        Livewire::test(ViewOrganizer::class, ['record' => $this->organizer->getRouteKey()])->assertOk()->assertSee('Indice de confiance')->assertSee('À surveiller');
    }

    // ── Sanctions graduées ────────────────────────────────────

    public function test_avertissement_notifie_sans_bloquer(): void
    {
        Livewire::test(ViewOrganizer::class, ['record' => $this->organizer->getRouteKey()])
            ->callAction('warn', data: ['reason' => 'Frais d\'inscription non remboursés'])->assertNotified('Avertissement envoyé.');

        $this->assertFalse($this->organizer->fresh()->isBlocked());
        $this->assertSame(UserSanction::WARNING, UserSanction::sole()->type);
        $this->assertSame("L'équipe Top Maracana t'adresse un avertissement : Frais d'inscription non remboursés",
            AppNotification::where('user_id', $this->organizer->id)->where('type', 'account_warning')->sole()->body);
    }

    public function test_suspension_temporaire_levee_automatiquement(): void
    {
        $bearer = fn () => tap(['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->captain)], function () {
            $this->app['auth']->forgetGuards();
            $this->app['tymon.jwt']->unsetToken();
        });

        Livewire::test(\App\Filament\Resources\Users\Pages\ViewUser::class, ['record' => $this->captain->getRouteKey()])
            ->callAction('suspend', data: ['reason' => 'Insultes', 'duration' => '3'])->assertNotified('Compte suspendu.');

        $this->getJson('/api/v1/auth/me', $bearer())->assertForbidden()->assertExactJson([
            'success' => false, 'code' => 'account_blocked',
            'message' => 'Ce compte est suspendu jusqu\'au 24/11/2026 à 10:00. Contactez le support Top Maracana.',
            'blocked_until' => '2026-11-24T10:00:00+00:00',
        ]);

        // Contact du support configuré : renvoyé à l'app (seulement les champs renseignés)
        config(['support.phone' => '+22670000000', 'support.email' => null]);
        $this->getJson('/api/v1/auth/me', $bearer())->assertForbidden()
            ->assertJsonPath('support', ['phone' => '+22670000000']);
        $this->assertSame(UserSanction::TEMPORARY, UserSanction::sole()->type);

        // 3 jours plus tard : levée automatique, sans action
        $this->at('2026-11-24 10:01:00');
        $this->getJson('/api/v1/auth/me', $bearer())->assertOk();
        $this->assertSame('Terminée le 24/11/2026 10:00', UserSanction::sole()->state());
    }

    public function test_suspension_definitive_puis_levee_par_un_admin(): void
    {
        $page = fn () => Livewire::test(\App\Filament\Resources\Users\Pages\ViewUser::class, ['record' => $this->captain->getRouteKey()]);

        $page()->callAction('suspend', data: ['reason' => 'Fraude', 'duration' => 'permanent']);
        $this->assertTrue($this->captain->fresh()->isBlocked());
        $this->assertNull($this->captain->fresh()->blocked_until);

        $this->at('2027-06-01 10:00:00');
        $this->assertTrue($this->captain->fresh()->isBlocked()); // définitive : toujours suspendu

        $this->actingAs($this->admin, 'web');
        $page()->callAction('unblock')->assertNotified('Suspension levée.');
        $this->assertFalse($this->captain->fresh()->isBlocked());
        $this->assertSame('Levée le 01/06/2027 10:00', UserSanction::sole()->state());
    }
}
