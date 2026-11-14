<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class CompetitionLaunchNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-17 10:00:00');
        CarbonImmutable::setTestNow('2026-10-17 10:00:00');

        // FCM "réel" (requête HTTP construite par FcmService) avec un faux jeton d'accès
        config(['services.firebase.project_id' => 'top-maracana-test']);
        $this->app->instance(FcmService::class, new class extends FcmService {
            protected function getAccessToken(): string
            {
                return 'jeton-de-test';
            }
        });

        $this->organizer = $this->user('orga@test.com', 'organizer');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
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

    /** Maracana de 4 équipes, samedi + dimanche, 16h et 18h, à partir du dimanche 1er novembre */
    private function competition(bool $withSchedule = true): Competition
    {
        $competition = Competition::create([
            'organizer_id' => $this->organizer->id, 'name' => 'Maracana de Ouaga', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => 4, 'players_per_team' => 2,
            'matches_per_day' => 2, 'status' => 'registration_open',
        ]);

        if ($withSchedule) {
            $competition->days()->create(['day_of_week' => 6]);
            $competition->days()->create(['day_of_week' => 0]);
            $competition->timeSlots()->create(['start_time' => '16:00', 'end_time' => '17:30']);
            $competition->timeSlots()->create(['start_time' => '18:00', 'end_time' => '19:30']);
        }

        return $competition;
    }

    /** Équipe inscrite par son manager via l'API (push new_registration à l'organisateur) */
    private function registerTeam(Competition $competition, int $i): Registration
    {
        $manager = $this->user("manager$i@test.com", 'team_manager');
        $team = Team::create(['manager_id' => $manager->id, 'name' => "Équipe $i"]);
        $players = [
            Player::create(['team_id' => $team->id, 'full_name' => "Gardien $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]),
            Player::create(['team_id' => $team->id, 'full_name' => "Joueur $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]),
        ];

        $id = $this->postJson("/api/v1/competitions/{$competition->id}/register", [
            'team_id' => $team->id, 'player_ids' => array_map(fn ($p) => $p->id, $players),
        ], $this->as($manager))->assertSuccessful()->json('registration.id');

        return Registration::find($id);
    }

    private function approve(Registration $registration)
    {
        return $this->patchJson("/api/v1/registrations/{$registration->id}/approve", [], $this->as($this->organizer));
    }

    /** @return list<array> messages FCM envoyés */
    private function sentPushes(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'fcm.googleapis.com'))
            ->map(fn ($pair) => $pair[0]->data()['message'])
            ->values()->all();
    }

    public function test_lancement_notifie_les_managers_et_l_organisateur(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/top-maracana-test/messages/1'])]);

        $competition = $this->competition();
        $registrations = collect(range(1, 4))->map(fn ($i) => $this->registerTeam($competition, $i));
        $registrations->each(fn ($r) => $this->approve($r)->assertOk());

        $this->assertSame('ongoing', $competition->fresh()->status);
        $launched = AppNotification::where('type', 'competition_launched')->get();
        $this->assertCount(5, $launched); // 4 managers + l'organisateur

        // Managers : premier match réel de l'équipe, en français
        foreach ($registrations as $registration) {
            $team = $registration->team;
            $first = GameMatch::where('competition_id', $competition->id)
                ->where(fn ($q) => $q->where('home_team_id', $team->id)->orWhere('away_team_id', $team->id))
                ->orderBy('match_date')->orderBy('match_time')->first();
            $opponent = $first->home_team_id === $team->id ? $first->awayTeam->name : $first->homeTeam->name;
            $day = match ($first->match_date->toDateString()) {
                '2026-11-01' => 'dimanche 1er novembre', '2026-11-07' => 'samedi 7 novembre', '2026-11-14' => 'samedi 14 novembre',
            };

            $notification = $launched->firstWhere('user_id', $team->manager_id);
            $this->assertSame("C'est parti !", $notification->title);
            $this->assertSame(
                "Le calendrier de Maracana de Ouaga est prêt. Ton premier match : $day à " . str_replace(':', 'h', substr($first->match_time, 0, 5)) . " contre $opponent.",
                $notification->body
            );
            $this->assertSame(['competition_id' => $competition->id, 'team_id' => $team->id], $notification->data);
        }

        // Organisateur
        $notification = $launched->firstWhere('user_id', $this->organizer->id);
        $this->assertSame('Maracana de Ouaga a démarré', $notification->title);
        $this->assertSame(
            '4 équipes, 6 matchs de poule programmés à partir du dimanche 1er novembre. Fin prévue le samedi 14 novembre.',
            $notification->body
        );
        $this->assertSame(['competition_id' => $competition->id], $notification->data);

        // Un push competition_launched par destinataire, avec l'id de la notification
        $pushes = collect($this->sentPushes())->where('data.type', 'competition_launched');
        $this->assertCount(5, $pushes);
        $this->assertEqualsCanonicalizing(
            $launched->pluck('id')->all(),
            $pushes->pluck('data.notification_id')->all()
        );
    }

    public function test_planification_impossible_aucune_notification_de_lancement(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'x'])]);

        $competition = $this->competition(withSchedule: false); // ni jours ni créneaux
        $registrations = collect(range(1, 4))->map(fn ($i) => $this->registerTeam($competition, $i));
        $registrations->take(3)->each(fn ($r) => $this->approve($r)->assertOk());

        $this->approve($registrations->last())->assertStatus(422);

        $this->assertSame('registration_open', $competition->fresh()->status);
        $this->assertSame(0, AppNotification::where('type', 'competition_launched')->count());
        $this->assertCount(0, collect($this->sentPushes())->where('data.type', 'competition_launched'));
    }

    public function test_echec_fcm_n_empeche_pas_l_approbation(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['message' => 'UNAVAILABLE']], 503)]);

        $competition = $this->competition();
        $registrations = collect(range(1, 4))->map(fn ($i) => $this->registerTeam($competition, $i));
        $registrations->each(fn ($r) => $this->approve($r)->assertOk());

        $this->assertSame('ongoing', $competition->fresh()->status);
        $this->assertSame(5, AppNotification::where('type', 'competition_launched')->count());
    }

    public function test_format_de_tous_les_push(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'x'])]);

        $competition = $this->competition();
        $registrations = collect(range(1, 5))->map(fn ($i) => $this->registerTeam($competition, $i)); // new_registration
        $this->patchJson("/api/v1/registrations/{$registrations[4]->id}/reject", [], $this->as($this->organizer))->assertOk(); // team_rejected
        $registrations->take(4)->each(fn ($r) => $this->approve($r)->assertOk()); // team_validated + competition_launched

        $pushes = $this->sentPushes();
        $this->assertEqualsCanonicalizing(
            ['new_registration', 'team_rejected', 'team_validated', 'competition_launched'],
            array_values(array_unique(array_column(array_column($pushes, 'data'), 'type')))
        );

        foreach ($pushes as $push) {
            $type = $push['data']['type'];
            $this->assertNotEmpty($push['notification']['title'], $type);
            $this->assertNotEmpty($push['notification']['body'], $type);
            $this->assertSame('high', $push['android']['priority'], $type);
            $this->assertSame('maracana_channel', $push['android']['notification']['channel_id'], $type);
            $this->assertSame($competition->id, $push['data']['competition_id'], $type);
            $this->assertSame($push['notification']['title'], $push['data']['title'], $type);
            $this->assertSame($push['notification']['body'], $push['data']['body'], $type);
            foreach ($push['data'] as $key => $value) {
                $this->assertIsString($value, "$type : data.$key doit être une chaîne");
            }
        }

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jeton-de-test'));
    }
}
