<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Logos d'équipe et affiches : URL complètes, sur l'adresse par laquelle la requête est arrivée.
 * (Le service du fichier en 200 passe par le serveur web et le lien public/storage :
 * il est vérifié en conditions réelles, pas dans PHPUnit.)
 */
class PublicFilesUrlTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->manager = User::forceCreate([
            'name' => 'Manager', 'email' => 'manager@test.com', 'password' => Hash::make('password'), 'role' => 'team_manager',
        ]);
    }

    private function headers(array $extra = []): array
    {
        // Les requêtes d'un test partagent l'application : repartir d'un guard JWT vierge
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->manager), 'Accept' => 'application/json'] + $extra;
    }

    private function players(): string
    {
        return json_encode([['full_name' => 'Gardien', 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]]);
    }

    /** Chemin sur le disque public correspondant à une URL /storage/... */
    private function pathFromUrl(string $url): string
    {
        return substr(parse_url($url, PHP_URL_PATH), strlen('/storage/'));
    }

    public function test_upload_d_un_logo_renvoie_une_url_complete(): void
    {
        $logo = $this->post('/api/v1/teams', [
            'name' => 'Les Étalons', 'players' => $this->players(), 'logo' => UploadedFile::fake()->image('logo.jpg'),
        ], $this->headers())->assertCreated()->json('team.logo');

        $this->assertMatchesRegularExpression('#^http://localhost/storage/teams/logos/[\w-]+\.jpg$#', $logo);
        Storage::disk('public')->assertExists($this->pathFromUrl($logo));

        // Même URL dans /teams/my et dans le détail de l'équipe
        $this->getJson('/api/v1/teams/my', $this->headers())->assertJsonPath('teams.0.logo', $logo);
        $this->getJson('/api/v1/teams/' . Team::first()->id)->assertJsonPath('team.logo', $logo);

        // La base garde le chemin relatif
        $this->assertSame($this->pathFromUrl($logo), Team::first()->getRawOriginal('logo'));
    }

    public function test_equipe_sans_logo(): void
    {
        $this->post('/api/v1/teams', ['name' => 'Sans logo', 'players' => $this->players()], $this->headers())
            ->assertCreated()
            ->assertJsonPath('team.logo', null);
    }

    public function test_sans_proxy_de_confiance_les_en_tetes_x_forwarded_sont_ignores(): void
    {
        // Sur le VPS (TRUSTED_PROXIES vide) : un client ne peut pas se faire passer pour une autre adresse
        config(['trustedproxy.proxies' => null]);
        $logo = $this->post('/api/v1/teams', [
            'name' => 'Sans proxy', 'players' => $this->players(), 'logo' => UploadedFile::fake()->image('logo.png'),
        ], $this->headers(['X-Forwarded-Host' => 'pirate.example']))->assertCreated()->json('team.logo');

        $this->assertStringNotContainsString('pirate.example', $logo);
    }

    public function test_derriere_un_proxy_l_url_suit_le_domaine_et_le_https(): void
    {
        // Comme une requête arrivant par ngrok
        config(['trustedproxy.proxies' => '*']);
        $logo = $this->post('/api/v1/teams', [
            'name' => 'Via ngrok', 'players' => $this->players(), 'logo' => UploadedFile::fake()->image('logo.png'),
        ], $this->headers([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host'  => 'abcd-1234.ngrok-free.app',
        ]))->assertCreated()->json('team.logo');

        $this->assertStringStartsWith('https://abcd-1234.ngrok-free.app/storage/teams/logos/', $logo);
    }

    public function test_remplacement_du_logo_supprime_l_ancien_fichier(): void
    {
        $first = $this->post('/api/v1/teams', [
            'name' => 'Équipe', 'players' => $this->players(), 'logo' => UploadedFile::fake()->image('a.jpg'),
        ], $this->headers())->json('team');

        $second = $this->post("/api/v1/teams/{$first['id']}", ['logo' => UploadedFile::fake()->image('b.jpg')], $this->headers())
            ->assertOk()->json('team.logo');

        Storage::disk('public')->assertMissing($this->pathFromUrl($first['logo']));
        Storage::disk('public')->assertExists($this->pathFromUrl($second));
    }

    public function test_poster_url_d_une_competition(): void
    {
        $organizer = User::forceCreate([
            'name' => 'Orga', 'email' => 'orga@test.com', 'password' => Hash::make('password'), 'role' => 'organizer',
        ]);
        Storage::disk('public')->put('competitions/posters/affiche.jpg', 'image');

        $avec = Competition::create([
            'organizer_id' => $organizer->id, 'name' => 'Avec affiche', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8, 'players_per_team' => 4,
            'status' => 'registration_open', 'poster_image' => 'competitions/posters/affiche.jpg',
        ]);
        $sans = Competition::create([
            'organizer_id' => $organizer->id, 'name' => 'Sans affiche', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8, 'players_per_team' => 4,
            'status' => 'registration_open',
        ]);

        $this->getJson("/api/v1/competitions/{$avec->id}")
            ->assertJsonPath('competition.poster_url', 'http://localhost/storage/competitions/posters/affiche.jpg')
            ->assertJsonMissingPath('competition.poster_image');

        $this->getJson("/api/v1/competitions/{$sans->id}")->assertJsonPath('competition.poster_url', null);
    }
}
