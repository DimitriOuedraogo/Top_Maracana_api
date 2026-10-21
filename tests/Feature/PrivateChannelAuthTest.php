<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Le mobile s'authentifie avec un JWT : il doit pouvoir s'abonner à ses canaux privés
 * via POST /api/broadcasting/auth, et uniquement aux siens.
 */
class PrivateChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $otherManager;
    private User $organizer;
    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        // Le broadcaster "null" des tests ne vérifie rien : on utilise Reverb (la signature se fait en local)
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1',
        ]);
        require base_path('routes/channels.php');

        $this->manager = $this->user('manager@test.com', 'team_manager');
        $this->otherManager = $this->user('autre@test.com', 'team_manager');
        $this->organizer = $this->user('orga@test.com', 'organizer');
        $this->team = Team::create(['manager_id' => $this->manager->id, 'name' => 'Les Étalons FC']);
    }

    private function user(string $email, string $role): User
    {
        return User::forceCreate([
            'name' => $email, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role,
        ]);
    }

    private function authorize(?User $user, string $channel)
    {
        $headers = $user ? ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)] : [];

        return $this->postJson('/api/broadcasting/auth', [
            'socket_id'    => '1234.5678',
            'channel_name' => $channel,
        ], $headers);
    }

    public function test_le_manager_accede_au_canal_de_son_equipe(): void
    {
        $this->authorize($this->manager, "private-team.{$this->team->id}")
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_un_autre_manager_est_refuse_sur_le_canal_de_l_equipe(): void
    {
        $this->authorize($this->otherManager, "private-team.{$this->team->id}")->assertForbidden();
    }

    public function test_l_organisateur_accede_a_son_canal(): void
    {
        $this->authorize($this->organizer, "private-organizer.{$this->organizer->id}")
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_un_manager_est_refuse_sur_le_canal_organisateur(): void
    {
        $this->authorize($this->manager, "private-organizer.{$this->organizer->id}")->assertForbidden();
    }

    public function test_sans_jwt_la_demande_est_refusee(): void
    {
        $this->authorize(null, "private-team.{$this->team->id}")->assertUnauthorized();
    }

    public function test_l_ancienne_route_web_n_existe_plus(): void
    {
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-team.x'])
            ->assertNotFound();
    }
}
