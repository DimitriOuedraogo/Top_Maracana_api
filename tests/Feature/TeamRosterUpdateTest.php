<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\MatchGoal;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Modifier l'effectif d'une équipe ne doit jamais effacer les buts, cartons et sélections de ses joueurs.
 */
class TeamRosterUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Team $team;
    private Player $goalkeeper;
    private Player $striker;
    private GameMatch $match;
    private Competition $competition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::forceCreate(['name' => 'Capitaine', 'phone' => '+22670000001', 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'team_manager']);
        $organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000002', 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'organizer']);
        $this->team = Team::create(['manager_id' => $this->manager->id, 'name' => 'Les Lions']);
        $this->goalkeeper = $this->team->players()->create(['full_name' => 'Issa Gardien', 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);
        $this->striker = $this->team->players()->create(['full_name' => 'Awa Buteuse', 'birth_date' => '2001-05-12', 'is_goalkeeper' => false]);
        $opponent = Team::create(['manager_id' => $organizer->id, 'name' => 'Les Aigles']);

        $this->competition = Competition::create(['organizer_id' => $organizer->id, 'name' => 'Maracana', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 3, 'status' => 'ongoing']);
        $registration = Registration::create(['competition_id' => $this->competition->id, 'team_id' => $this->team->id, 'status' => 'approved']);
        $registration->players()->attach([$this->goalkeeper->id, $this->striker->id]);

        $this->match = GameMatch::create(['competition_id' => $this->competition->id, 'home_team_id' => $this->team->id, 'away_team_id' => $opponent->id,
            'match_date' => '2026-11-01', 'week_number' => 1, 'day_of_week' => 0, 'match_time' => '16:00', 'round_type' => 'group', 'status' => 'played']);
        MatchGoal::create(['match_id' => $this->match->id, 'team_id' => $this->team->id, 'player_id' => $this->striker->id, 'minute' => 10]);
        MatchGoal::create(['match_id' => $this->match->id, 'team_id' => $this->team->id, 'player_id' => $this->striker->id, 'minute' => 30]);
        MatchCard::create(['match_id' => $this->match->id, 'team_id' => $this->team->id, 'player_id' => $this->striker->id, 'card_type' => 'yellow', 'minute' => 40]);
    }

    private function updateRoster(array $players)
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return $this->postJson("/api/v1/teams/{$this->team->id}", ['players' => $players], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->manager)]);
    }

    private function roster(string $goalkeeperName = 'Issa Gardien', string $strikerName = 'Awa Buteuse'): array
    {
        return [
            ['full_name' => $goalkeeperName, 'birth_date' => '2000-01-01', 'is_goalkeeper' => true],
            ['full_name' => $strikerName, 'birth_date' => '2001-05-12', 'is_goalkeeper' => false],
        ];
    }

    private function assertStrikerHistoryKept(): void
    {
        $this->assertSame(2, MatchGoal::where('player_id', $this->striker->id)->count());
        $this->assertSame(1, MatchCard::where('player_id', $this->striker->id)->count());
        $this->assertTrue($this->competition->registrations()->sole()->players->contains('id', $this->striker->id));
    }

    public function test_renvoyer_le_meme_effectif_sans_id_garde_les_joueurs_et_leurs_buts(): void
    {
        // L'app actuelle renvoie toute la liste, sans id : les joueurs sont reconnus par nom et date de naissance
        $this->updateRoster($this->roster('issa gardien', '  Awa Buteuse '))->assertOk();
        $this->updateRoster([...$this->roster(), ['full_name' => 'Nouveau Milieu', 'birth_date' => '2002-03-03', 'is_goalkeeper' => false]])->assertOk();

        $this->assertSame([$this->goalkeeper->id, $this->striker->id], Player::where('team_id', $this->team->id)->whereIn('full_name', ['Issa Gardien', 'Awa Buteuse'])->orderBy('full_name', 'desc')->pluck('id')->all());
        $this->assertSame(3, $this->team->players()->count());
        $this->assertStrikerHistoryKept();
    }

    public function test_corriger_un_nom_par_son_id(): void
    {
        $roster = $this->roster();
        $roster[1] = ['id' => $this->striker->id, 'full_name' => 'Awa Traoré', 'birth_date' => '2001-05-12', 'is_goalkeeper' => false];

        $this->updateRoster($roster)->assertOk();

        $this->assertSame('Awa Traoré', $this->striker->fresh()->full_name);
        $this->assertStrikerHistoryKept();

        $this->getJson("/api/v1/competitions/{$this->competition->id}/scorers")->assertOk()
            ->assertJsonPath('scorers.0.player', ['id' => $this->striker->id, 'full_name' => 'Awa Traoré']);
    }

    public function test_joueur_retire_archive_avec_son_historique_puis_reintegre(): void
    {
        $this->updateRoster([$this->roster()[0], ['full_name' => 'Remplaçant', 'birth_date' => '2003-01-01', 'is_goalkeeper' => false]])->assertOk()
            ->assertJsonCount(2, 'team.players');

        // Retiré de l'effectif, mais ses buts, son carton et sa sélection restent
        $this->assertSoftDeleted($this->striker);
        $this->assertStrikerHistoryKept();
        $this->getJson("/api/v1/competitions/{$this->competition->id}/scorers")->assertOk()
            ->assertJsonPath('scorers.0.player.full_name', 'Awa Buteuse')->assertJsonPath('scorers.0.goals', 2);
        $events = collect($this->getJson("/api/v1/matches/{$this->match->id}")->assertOk()->json('match.events'));
        $this->assertSame(['Awa Buteuse'], $events->where('type', 'goal')->pluck('player.full_name')->unique()->values()->all());

        // Plus dans les statistiques de l'équipe actuelle
        $this->getJson("/api/v1/teams/{$this->team->id}/stats", ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->manager)])->assertOk()
            ->assertJsonMissing(['id' => $this->striker->id]);

        // De retour dans la liste : réintégré avec son id et ses statistiques
        $this->updateRoster($this->roster())->assertOk();
        $this->assertNotSoftDeleted($this->striker);
        $this->assertSame(2, $this->team->players()->count());
        $this->getJson("/api/v1/teams/{$this->team->id}/stats", ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->manager)])->assertOk()
            ->assertJsonPath('players.0.id', $this->striker->id)->assertJsonPath('players.0.goals', 2);
    }

    public function test_id_d_un_autre_effectif_refuse(): void
    {
        $other = Team::create(['manager_id' => $this->manager->id, 'name' => 'Autre'])
            ->players()->create(['full_name' => 'Ailleurs', 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);

        $roster = $this->roster();
        $roster[0]['id'] = $other->id;
        $this->updateRoster($roster)->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath('errors.players.0', 'Un joueur envoyé n\'appartient pas à cette équipe.');

        $this->updateRoster([['id' => 'pas-un-uuid'] + $this->roster()[0]])->assertStatus(422)->assertJsonValidationErrors('players.0.id');

        // Rien n'a bougé
        $this->assertSame(2, $this->team->players()->count());
        $this->assertSame('Ailleurs', $other->fresh()->full_name);
    }
}
