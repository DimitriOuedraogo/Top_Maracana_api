<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Support\NationalIdPhotoPurger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * La CNIB des joueurs n'est plus demandée, ni stockée, ni renvoyée.
 */
class TeamWithoutNationalIdTest extends TestCase
{
    use RefreshDatabase;

    private const CNIB_KEYS = ['national_id_number', 'national_id_photo', 'has_national_id'];

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->manager = $this->user('manager@test.com', 'team_manager');
    }

    private function user(string $email, string $role): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role]);
    }

    private function bearer(User $user): array
    {
        // Les requêtes d'un test partagent l'application : repartir d'un guard JWT vierge
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user), 'Accept' => 'application/json'];
    }

    private function players(array $extra = []): array
    {
        return [
            ['full_name' => 'Gardien', 'birth_date' => '2000-01-01', 'is_goalkeeper' => true] + $extra,
            ['full_name' => 'Joueur', 'birth_date' => '2001-02-03', 'is_goalkeeper' => false] + $extra,
        ];
    }

    private function assertNoNationalId(array $players): void
    {
        $this->assertNotEmpty($players);
        foreach ($players as $player) {
            foreach (self::CNIB_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $player);
            }
        }
    }

    public function test_les_colonnes_cnib_n_existent_plus(): void
    {
        $this->assertFalse(Schema::hasColumn('players', 'national_id_number'));
        $this->assertFalse(Schema::hasColumn('players', 'national_id_photo'));
    }

    public function test_creation_d_equipe_sans_cnib(): void
    {
        $response = $this->postJson('/api/v1/teams', ['name' => 'Les Étalons', 'players' => $this->players()], $this->bearer($this->manager))
            ->assertCreated();

        $this->assertNoNationalId($response->json('team.players'));
        $this->assertSame(
            ['birth_date', 'created_at', 'full_name', 'id', 'is_goalkeeper', 'team_id', 'updated_at'],
            collect(array_keys($response->json('team.players.0')))->sort()->values()->all()
        );
    }

    public function test_ancienne_app_avec_cnib_et_photo_ignorees_sans_erreur(): void
    {
        // Ancienne version de l'app : multipart, players en JSON avec un numéro, photos national_id_photos[i]
        $response = $this->post('/api/v1/teams', [
            'name'               => 'Ancienne app',
            'players'            => json_encode($this->players(['national_id_number' => 'B123456'])),
            'national_id_photos' => [UploadedFile::fake()->image('cnib.jpg')],
        ], $this->bearer($this->manager))->assertCreated();

        $this->assertNoNationalId($response->json('team.players'));
        $this->assertSame(2, Player::count());
        $this->assertSame([], Storage::disk('public')->allFiles()); // aucune photo enregistrée
    }

    public function test_creation_avec_logo_en_multipart(): void
    {
        $response = $this->post('/api/v1/teams', [
            'name'    => 'Avec logo',
            'players' => json_encode($this->players()),
            'logo'    => UploadedFile::fake()->image('logo.png'),
        ], $this->bearer($this->manager))->assertCreated();

        // L'API renvoie l'URL complète ; la base et le disque gardent le chemin relatif
        $this->assertStringStartsWith('http://localhost/storage/teams/logos/', $response->json('team.logo'));
        $logo = Team::find($response->json('team.id'))->getRawOriginal('logo');
        $this->assertStringStartsWith('teams/logos/', $logo);
        Storage::disk('public')->assertExists($logo);
        $this->assertSame([$logo], Storage::disk('public')->allFiles());
    }

    public function test_mes_equipes_et_inscriptions_sans_cnib(): void
    {
        $organizer = $this->user('orga@test.com', 'organizer');
        $competition = Competition::create([
            'organizer_id' => $organizer->id, 'name' => 'Maracana', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8,
            'players_per_team' => 2, 'status' => 'registration_open',
        ]);

        $teamId = $this->postJson('/api/v1/teams', ['name' => 'Les Étalons', 'players' => $this->players()], $this->bearer($this->manager))
            ->json('team.id');
        $this->postJson("/api/v1/competitions/{$competition->id}/register", [
            'team_id'    => $teamId,
            'player_ids' => Team::find($teamId)->players->pluck('id')->all(),
        ], $this->bearer($this->manager))->assertSuccessful();

        // GET /api/teams/my : joueurs de l'équipe et joueurs de l'inscription
        $my = $this->getJson('/api/v1/teams/my', $this->bearer($this->manager))->assertOk();
        $this->assertNoNationalId($my->json('teams.0.players'));
        $this->assertNoNationalId($my->json('teams.0.registrations.0.players'));

        // Détail des inscriptions côté organisateur
        $registrations = $this->getJson("/api/v1/competitions/{$competition->id}/registrations", $this->bearer($organizer))
            ->assertOk();
        $this->assertNoNationalId($registrations->json('registrations.0.players'));
    }

    public function test_purge_des_photos_existantes(): void
    {
        $disk = Storage::disk('public');
        $disk->put('players/cnib/a.jpg', 'x');
        $disk->put('players/cnib/b.jpg', 'x');
        $disk->put('teams/logos/logo.png', 'x');

        $report = NationalIdPhotoPurger::purge([
            'players/cnib/a.jpg',
            'players/cnib/b.jpg',
            'players/cnib/disparue.jpg',   // référence sans fichier
            '/tmp/phpA1B2C3',               // chemin temporaire absolu : jamais touché
            'C:\\Windows\\cnib.jpg',
            '../.env',
            'teams/../.env',
            null,
        ], $disk);

        $this->assertSame(['deleted' => 2, 'missing' => 1, 'ignored' => 5, 'removed_dirs' => 2], $report);
        $this->assertSame(['teams/logos/logo.png'], $disk->allFiles());
        $this->assertSame(['teams', 'teams/logos'], $disk->allDirectories());
    }
}
