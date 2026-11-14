<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Services\CompetitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Toutes les erreurs de l'API ont le même format : { success: false, code, message }.
 */
class ApiErrorFormatTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function user(string $phone): User
    {
        return User::forceCreate(['name' => $phone, 'phone' => $phone, 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'team_manager']);
    }

    public function test_erreurs_metier_avec_un_code_generique_selon_le_statut(): void
    {
        // 404 levée par un service
        $this->getJson('/api/v1/competitions/00000000-0000-0000-0000-000000000000')->assertNotFound()
            ->assertExactJson(['success' => false, 'code' => 'not_found', 'message' => 'Compétition introuvable.']);

        // 403 levée par un service (contrôleur qui n'avait pas de code avant)
        $team = Team::create(['manager_id' => $this->user('+22670000001')->id, 'name' => 'Les Lions']);
        $this->deleteJson("/api/v1/teams/{$team->id}", [], $this->as($this->user('+22670000002')))->assertForbidden()
            ->assertExactJson(['success' => false, 'code' => 'forbidden', 'message' => 'Action non autorisée.']);
    }

    public function test_route_inconnue_et_methode_non_autorisee(): void
    {
        $this->getJson('/api/v1/route-qui-n-existe-pas')->assertNotFound()
            ->assertExactJson(['success' => false, 'code' => 'not_found', 'message' => 'Ressource introuvable.']);

        $this->putJson('/api/v1/competitions')->assertStatus(405)
            ->assertJsonPath('code', 'method_not_allowed')
            ->assertJsonPath('message', 'Méthode non autorisée pour cette adresse.');
    }

    public function test_identifiant_mal_forme_404_au_lieu_de_500(): void
    {
        $user = $this->user('+22670000001');
        $notFound = ['success' => false, 'code' => 'not_found', 'message' => 'Ressource introuvable.'];

        foreach (['/api/v1/competitions/abc', '/api/v1/competitions/123/matches', '/api/v1/teams/abc', '/api/v1/groups/abc', '/api/v1/matches/abc',
                  '/api/v1/competitions/abc/scorers', "/api/v1/competitions/' OR 1=1 --/teams"] as $url) {
            $this->getJson($url)->assertNotFound()->assertExactJson($notFound);
        }
        foreach (['/api/v1/registrations/abc/approve', '/api/v1/notifications/abc/read'] as $url) {
            $this->patchJson($url, [], $this->as($user))->assertNotFound()->assertExactJson($notFound);
        }
        $this->deleteJson('/api/v1/matches/00000000-0000-0000-0000-000000000000/events/abc', [], $this->as($user))->assertNotFound();

        // « my » reste une route à part, quel que soit l'ordre de déclaration
        $this->getJson('/api/v1/teams/my', $this->as($user))->assertOk();
        $this->getJson('/api/v1/competitions/my', $this->as($user))->assertOk();
    }

    public function test_erreur_serveur_sans_detail_technique_hors_debug(): void
    {
        config(['app.debug' => false]);
        $this->mock(CompetitionService::class, fn ($m) => $m->shouldReceive('getPublicCompetitions')
            ->andThrow(new \RuntimeException('SQLSTATE[08006] connexion refusée à 10.0.0.5')));

        $this->getJson('/api/v1/competitions')->assertStatus(500)
            ->assertExactJson(['success' => false, 'code' => 'server_error', 'message' => 'Erreur serveur. Réessayez plus tard.']);

        // En mode debug (local), le détail reste visible pour le développement
        config(['app.debug' => true]);
        $this->getJson('/api/v1/competitions')->assertStatus(500)
            ->assertJsonPath('code', 'server_error')
            ->assertJsonPath('message', 'SQLSTATE[08006] connexion refusée à 10.0.0.5');
    }

    public function test_les_formats_existants_sont_conserves(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()
            ->assertExactJson(['success' => false, 'code' => 'unauthenticated', 'message' => 'Non authentifié.']);

        $this->postJson('/api/v1/auth/login', [])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['phone', 'pin', 'device_name']]);
    }
}
