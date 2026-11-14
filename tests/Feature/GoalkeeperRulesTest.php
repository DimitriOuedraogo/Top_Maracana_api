<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Gardiens : au moins 1 dans l'effectif d'une équipe (création et modification)
 * et au moins 1 dans la sélection inscrite à un maracana, sans maximum.
 */
class GoalkeeperRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = User::forceCreate([
            'name' => 'Manager', 'email' => 'manager@test.com', 'password' => Hash::make('password'), 'role' => 'team_manager',
        ]);
    }

    private function bearer(): array
    {
        // Les requêtes d'un test partagent l'application : repartir d'un guard JWT vierge
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->manager)];
    }

    /** @param list<bool> $goalkeepers un booléen par joueur */
    private function players(array $goalkeepers): array
    {
        return array_map(fn ($isGoalkeeper, $i) => [
            'full_name' => "Joueur $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => $isGoalkeeper,
        ], $goalkeepers, array_keys($goalkeepers));
    }

    private function createTeam(array $goalkeepers)
    {
        return $this->postJson('/api/v1/teams', ['name' => 'Les Étalons', 'players' => $this->players($goalkeepers)], $this->bearer());
    }

    public function test_creation_avec_plusieurs_gardiens(): void
    {
        $this->createTeam([true, true, false])
            ->assertCreated()
            ->assertJsonCount(3, 'team.players');
    }

    public function test_creation_sans_gardien_refusee(): void
    {
        $this->createTeam([false, false])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Vous devez avoir au moins 1 gardien de but.');
    }

    public function test_modification_meme_regle_que_la_creation(): void
    {
        $id = $this->createTeam([true, false])->json('team.id');

        // Plusieurs gardiens : accepté
        $this->postJson("/api/v1/teams/$id", ['players' => $this->players([true, true, true, false])], $this->bearer())
            ->assertOk();
        $this->assertSame(3, Team::find($id)->players()->where('is_goalkeeper', true)->count());

        // Aucun gardien : refusé, et l'effectif existant n'est pas touché
        $this->postJson("/api/v1/teams/$id", ['players' => $this->players([false, false])], $this->bearer())
            ->assertStatus(400)
            ->assertJsonPath('message', 'Vous devez avoir au moins 1 gardien de but.');
        $this->assertSame(4, Team::find($id)->players()->count());
    }

    public function test_selection_pour_un_maracana(): void
    {
        $organizer = User::forceCreate([
            'name' => 'Orga', 'email' => 'orga@test.com', 'password' => Hash::make('password'), 'role' => 'organizer',
        ]);
        $competition = Competition::create([
            'organizer_id' => $organizer->id, 'name' => 'Maracana', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8,
            'players_per_team' => 3, 'status' => 'registration_open',
        ]);

        $team = Team::find($this->createTeam([true, true, false, false, false])->json('team.id'));
        $goalkeepers = $team->players->where('is_goalkeeper', true)->pluck('id')->values();
        $fieldPlayers = $team->players->where('is_goalkeeper', false)->pluck('id')->values();

        // Aucun gardien dans la sélection : refusé
        $this->postJson("/api/v1/competitions/{$competition->id}/register", [
            'team_id' => $team->id, 'player_ids' => $fieldPlayers->all(),
        ], $this->bearer())
            ->assertStatus(400)
            ->assertJsonPath('message', 'La sélection doit inclure au moins 1 gardien de but.');

        // Titulaire + remplaçant : accepté
        $this->postJson("/api/v1/competitions/{$competition->id}/register", [
            'team_id' => $team->id, 'player_ids' => [$goalkeepers[0], $goalkeepers[1], $fieldPlayers[0]],
        ], $this->bearer())->assertSuccessful();
    }
}
