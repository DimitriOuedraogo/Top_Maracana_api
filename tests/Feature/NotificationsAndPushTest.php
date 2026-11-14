<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class NotificationsAndPushTest extends TestCase
{
    use RefreshDatabase;

    /** Push envoyés pendant le test : [token, titre, corps, data] */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(FcmService::class, function ($mock) {
            $mock->shouldReceive('send')->andReturnUsing(function (...$args) {
                $this->pushes[] = $args;
            });
        });
    }

    private function user(string $email, string $role, ?string $fcmToken = null): User
    {
        return User::forceCreate([
            'name' => $email, 'email' => $email, 'password' => Hash::make('password'),
            'role' => $role, 'fcm_token' => $fcmToken,
        ]);
    }

    private function bearer(User $user): array
    {
        // Dans un test, les requêtes partagent l'application : le guard et le singleton JWT
        // garderaient l'utilisateur de la requête précédente (en production, chaque requête repart de zéro)
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    /** Équipe de 2 joueurs (1 gardien) inscrite par son manager via l'API. */
    private function registerTeam(Competition $competition, string $email): array
    {
        $manager = $this->user($email, 'team_manager', "token-$email");
        $team = Team::create(['manager_id' => $manager->id, 'name' => "Équipe $email"]);
        $players = [
            Player::create(['team_id' => $team->id, 'full_name' => 'Gardien', 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]),
            Player::create(['team_id' => $team->id, 'full_name' => 'Joueur', 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]),
        ];

        $registrationId = $this->postJson("/api/v1/competitions/{$competition->id}/register", [
            'team_id' => $team->id,
            'player_ids' => array_map(fn ($p) => $p->id, $players),
        ], $this->bearer($manager))->assertSuccessful()->json('registration.id');

        return [$manager, $team, $registrationId];
    }

    private function competition(User $organizer): Competition
    {
        return Competition::create([
            'organizer_id' => $organizer->id, 'name' => 'Maracana test', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8,
            'players_per_team' => 2, 'status' => 'registration_open',
        ]);
    }

    // ── Token FCM ────────────────────────────────────────────────

    public function test_la_deconnexion_retire_le_token_fcm(): void
    {
        $user = $this->user('a@test.com', 'organizer', 'token-telephone');

        $this->postJson('/api/v1/auth/logout', [], $this->bearer($user))->assertOk();

        $this->assertNull($user->fresh()->fcm_token);
    }

    public function test_un_telephone_qui_change_de_compte_quitte_l_ancien(): void
    {
        $ancien = $this->user('ancien@test.com', 'team_manager', 'token-telephone');
        $nouveau = $this->user('nouveau@test.com', 'team_manager');
        $autre = $this->user('autre@test.com', 'team_manager', 'token-autre-telephone');

        $this->patchJson('/api/v1/auth/device-token', ['fcm_token' => 'token-telephone'], $this->bearer($nouveau))
            ->assertOk();

        $this->assertNull($ancien->fresh()->fcm_token);
        $this->assertSame('token-telephone', $nouveau->fresh()->fcm_token);
        $this->assertSame('token-autre-telephone', $autre->fresh()->fcm_token);
    }

    // ── Données des push ─────────────────────────────────────────

    public function test_les_push_contiennent_les_identifiants(): void
    {
        $organizer = $this->user('orga@test.com', 'organizer', 'token-orga');
        $competition = $this->competition($organizer);

        [$manager1, $team1, $registration1] = $this->registerTeam($competition, 'm1@test.com');
        [$manager2, $team2, $registration2] = $this->registerTeam($competition, 'm2@test.com');

        $this->patchJson("/api/v1/registrations/$registration1/approve", [], $this->bearer($organizer))->assertOk();
        $this->patchJson("/api/v1/registrations/$registration2/reject", [], $this->bearer($organizer))->assertOk();

        $this->assertCount(4, $this->pushes); // 2 inscriptions + 1 validation + 1 refus
        $pushes = collect($this->pushes)->keyBy(fn ($push) => $push[3]['type'] . ':' . $push[3]['registration_id']);

        $expected = [
            ['new_registration', $organizer, $team1, $registration1],
            ['new_registration', $organizer, $team2, $registration2],
            ['team_validated', $manager1, $team1, $registration1],
            ['team_rejected', $manager2, $team2, $registration2],
        ];

        foreach ($expected as [$type, $recipient, $team, $registrationId]) {
            $key = "$type:$registrationId";
            $push = $pushes[$key] ?? $this->fail("Push $key absent");
            $this->assertSame($recipient->fcm_token, $push[0], "destinataire de $key");
            $data = $push[3];

            $notification = AppNotification::where('user_id', $recipient->id)->where('type', $type)
                ->where('data->registration_id', $registrationId)->firstOrFail();

            $expectedData = [
                'type'            => $type,
                'notification_id' => $notification->id,
                'competition_id'  => $competition->id,
                'team_id'         => $team->id,
                'registration_id' => $registrationId,
            ];
            // Refus sans motif (corps vide) : champs du motif vides dans le push (détails dans RegistrationRejectionTest)
            if ($type === 'team_rejected') {
                $expectedData += ['rejection_reason' => '', 'rejection_reason_label' => ''];
            }

            $this->assertSame($expectedData, $data, $key);
        }
    }

    // ── Historique ───────────────────────────────────────────────

    public function test_historique_pagine_et_filtre_non_lues(): void
    {
        $user = $this->user('u@test.com', 'team_manager');

        for ($i = 1; $i <= 35; $i++) {
            $notification = AppNotification::create([
                'user_id' => $user->id, 'type' => 'team_validated', 'title' => "N$i", 'body' => 'x', 'data' => [],
                'read_at' => $i <= 5 ? now() : null,
            ]);
            $notification->forceFill(['created_at' => now()->subMinutes(100 - $i)])->save();
        }
        $this->user('autre@test.com', 'team_manager'); // ne doit rien voir des notifications de $user

        // Sans paramètre : 30 plus récentes, comme avant (compatibilité)
        $this->getJson('/api/v1/notifications', $this->bearer($user))
            ->assertOk()
            ->assertJsonCount(30, 'notifications')
            ->assertJsonPath('notifications.0.title', 'N35')
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 30, 'total' => 35, 'last_page' => 2, 'has_more' => true]);

        $this->getJson('/api/v1/notifications?page=4&per_page=10', $this->bearer($user))
            ->assertJsonCount(5, 'notifications')
            ->assertJsonPath('notifications.0.title', 'N5')
            ->assertJsonPath('meta.has_more', false);

        $this->getJson('/api/v1/notifications?unread=1&per_page=100', $this->bearer($user))
            ->assertJsonCount(30, 'notifications')
            ->assertJsonPath('meta.total', 30);

        $this->getJson('/api/v1/notifications?per_page=500', $this->bearer($user))->assertStatus(422);
    }

    public function test_suppression_d_une_notification(): void
    {
        $user = $this->user('u@test.com', 'team_manager');
        $other = $this->user('autre@test.com', 'team_manager');
        $own = AppNotification::create(['user_id' => $user->id, 'type' => 't', 'title' => 'a', 'body' => 'b', 'data' => []]);
        $notMine = AppNotification::create(['user_id' => $other->id, 'type' => 't', 'title' => 'a', 'body' => 'b', 'data' => []]);

        $this->deleteJson("/api/v1/notifications/{$own->id}", [], $this->bearer($user))
            ->assertOk()
            ->assertJsonPath('message', 'Notification supprimée.');
        $this->assertModelMissing($own);

        // Impossible de supprimer la notification d'un autre utilisateur
        $this->deleteJson("/api/v1/notifications/{$notMine->id}", [], $this->bearer($user))->assertNotFound();
        $this->assertModelExists($notMine);
    }
}
