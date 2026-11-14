<?php

namespace Tests\Feature;

use App\Events\TeamRejected;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class RegistrationRejectionTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;
    private User $manager;
    private Competition $competition;
    private Team $team;
    private string $registrationId;

    /** Push envoyés pendant le test : [token, titre, corps, data] */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(FcmService::class, fn ($mock) => $mock->shouldReceive('send')
            ->andReturnUsing(function (...$args) {
                $this->pushes[] = $args;
            }));

        $this->organizer = $this->user('orga@test.com', 'organizer');
        $this->manager = $this->user('manager@test.com', 'team_manager');
        $this->competition = Competition::create([
            'organizer_id' => $this->organizer->id, 'name' => 'Maracana Test Cup', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8,
            'players_per_team' => 2, 'status' => 'registration_open',
        ]);
        $this->team = Team::create(['manager_id' => $this->manager->id, 'name' => 'Les Étalons']);
        $this->team->players()->create(['full_name' => 'Gardien', 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);
        $this->team->players()->create(['full_name' => 'Joueur', 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);

        $this->registrationId = $this->register()->json('registration.id');
    }

    private function user(string $email, string $role): User
    {
        return User::forceCreate([
            'name' => $email, 'email' => $email, 'password' => Hash::make('password'),
            'role' => $role, 'fcm_token' => "token-$email",
        ]);
    }

    private function as(User $user): array
    {
        // Les requêtes d'un test partagent l'application : repartir d'un guard JWT vierge
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    /** En-têtes HTTP au format $_SERVER, pour $this->call() avec un corps brut */
    private function serverHeaders(array $headers): array
    {
        return collect($headers)->mapWithKeys(fn ($value, $name) => ['HTTP_' . strtoupper($name) => $value])->all();
    }

    private function register()
    {
        return $this->postJson("/api/v1/competitions/{$this->competition->id}/register", [
            'team_id' => $this->team->id, 'player_ids' => $this->team->players()->pluck('id')->all(),
        ], $this->as($this->manager))->assertSuccessful();
    }

    private function reject(array $body)
    {
        return $this->patchJson("/api/v1/registrations/{$this->registrationId}/reject", $body, $this->as($this->organizer));
    }

    public function test_refus_avec_motif_visible_par_l_organisateur_et_le_chef_d_equipe(): void
    {
        $response = $this->reject(['reason' => 'missing_goalkeeper', 'message' => 'Aucun gardien dans la sélection.'])
            ->assertOk()
            ->assertJsonPath('registration.status', 'rejected')
            ->assertJsonPath('registration.rejection.reason', 'missing_goalkeeper')
            ->assertJsonPath('registration.rejection.reason_label', 'Gardien manquant')
            ->assertJsonPath('registration.rejection.message', 'Aucun gardien dans la sélection.')
            ->assertJsonMissingPath('registration.rejection_reason');

        $this->assertNotNull($response->json('registration.rejection.rejected_at'));

        $registration = Registration::find($this->registrationId);
        $this->assertSame('missing_goalkeeper', $registration->rejection_reason);
        $this->assertSame('Aucun gardien dans la sélection.', $registration->rejection_message);
        $this->assertNotNull($registration->rejected_at);

        $expected = $response->json('registration.rejection');

        $this->getJson("/api/v1/competitions/{$this->competition->id}/registrations", $this->as($this->organizer))
            ->assertOk()->assertJsonPath('registrations.0.rejection', $expected);

        $this->getJson('/api/v1/teams/my', $this->as($this->manager))
            ->assertOk()->assertJsonPath('teams.0.registrations.0.rejection', $expected);
    }

    public function test_inscription_non_refusee_sans_rejection(): void
    {
        $this->getJson('/api/v1/teams/my', $this->as($this->manager))
            ->assertJsonPath('teams.0.registrations.0.status', 'pending')
            ->assertJsonPath('teams.0.registrations.0.rejection', null);
    }

    public function test_validation_du_motif(): void
    {
        $this->reject(['message' => 'Sans motif'])->assertStatus(422)
            ->assertJsonValidationErrors(['reason' => 'Le motif du refus est obligatoire.']);

        $this->reject(['reason' => 'inconnu'])->assertStatus(422)
            ->assertJsonValidationErrors(['reason' => 'Le motif du refus est invalide.']);

        $this->reject(['reason' => 'other'])->assertStatus(422)
            ->assertJsonValidationErrors(['message' => 'Précisez le motif du refus.']);

        $this->reject(['reason' => 'incomplete_team', 'message' => Str::repeat('a', 501)])->assertStatus(422)
            ->assertJsonValidationErrors(['message' => 'Les précisions ne doivent pas dépasser 500 caractères.']);

        // Corps présent mais illisible (ex. accents mal encodés) : 422, pas un refus sans motif
        $this->call('PATCH', "/api/v1/registrations/{$this->registrationId}/reject", [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ] + $this->serverHeaders($this->as($this->organizer)), "{\"reason\":\"other\",\"message\":\"s\xE9lection\"}")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame('pending', Registration::find($this->registrationId)->status);

        // "other" avec précisions : accepté
        $this->reject(['reason' => 'other', 'message' => 'Paiement non reçu.'])->assertOk()
            ->assertJsonPath('registration.rejection.reason_label', 'Autre motif');
    }

    // Le motif est facultatif : corps vide = refus sans motif
    public function test_refus_sans_motif_avec_corps_vide(): void
    {
        $this->reject([])
            ->assertOk()
            ->assertJsonPath('registration.status', 'rejected')
            ->assertJsonPath('registration.rejection.reason', null)
            ->assertJsonPath('registration.rejection.reason_label', null);

        $this->assertSame(
            'Votre inscription à Maracana Test Cup a été refusée.',
            AppNotification::where('type', 'team_rejected')->value('body')
        );
    }

    public function test_notification_push_et_temps_reel_contiennent_le_motif(): void
    {
        Event::fake([TeamRejected::class]);

        $this->reject(['reason' => 'competition_full', 'message' => 'Les 8 places sont prises.'])->assertOk();

        $notification = AppNotification::where('user_id', $this->manager->id)->where('type', 'team_rejected')->firstOrFail();
        $this->assertSame('Votre inscription à Maracana Test Cup a été refusée. Motif : Tournoi complet.', $notification->body);
        $this->assertSame([
            'competition_id'         => $this->competition->id,
            'team_id'                => $this->team->id,
            'registration_id'        => $this->registrationId,
            'rejection_reason'       => 'competition_full',
            'rejection_reason_label' => 'Tournoi complet',
            'rejection_message'      => 'Les 8 places sont prises.',
        ], $notification->data);

        $push = collect($this->pushes)->firstWhere(fn ($p) => $p[3]['type'] === 'team_rejected');
        $this->assertSame('token-manager@test.com', $push[0]);
        $this->assertSame($notification->body, $push[2]);
        $this->assertSame('competition_full', $push[3]['rejection_reason']);
        $this->assertSame('Tournoi complet', $push[3]['rejection_reason_label']);
        $this->assertSame($notification->id, $push[3]['notification_id']);

        Event::assertDispatched(TeamRejected::class, function (TeamRejected $event) {
            $payload = $event->broadcastWith();

            return $payload['rejection']['reason'] === 'competition_full'
                && $payload['rejection']['reason_label'] === 'Tournoi complet'
                && $payload['rejection']['message'] === 'Les 8 places sont prises.';
        });
    }

    public function test_reinscription_apres_refus_efface_le_motif(): void
    {
        $this->reject(['reason' => 'age_not_compliant'])->assertOk();

        $this->register()
            ->assertJsonPath('registration.status', 'pending')
            ->assertJsonPath('registration.rejection', null);

        $registration = Registration::find($this->registrationId);
        $this->assertNull($registration->rejection_reason);
        $this->assertNull($registration->rejection_message);
        $this->assertNull($registration->rejected_at);

        $this->getJson('/api/v1/teams/my', $this->as($this->manager))
            ->assertJsonPath('teams.0.registrations.0.rejection', null);
    }
}
