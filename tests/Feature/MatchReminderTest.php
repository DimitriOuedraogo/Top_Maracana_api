<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MatchReminderTest extends TestCase
{
    use RefreshDatabase;

    /** Push envoyés : [token, titre, corps, data] */
    private array $pushes = [];

    private User $homeManager;
    private User $awayManager;
    private Competition $competition;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-06 10:00:00');
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send')->andReturnUsing(function (...$args) {
            $this->pushes[] = $args;
        }));

        $this->homeManager = $this->user('home@test.com');
        $this->awayManager = $this->user('away@test.com');
        $this->competition = Competition::create([
            'organizer_id' => $this->user('orga@test.com')->id, 'name' => 'Maracana de Ouaga', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 3, 'status' => 'ongoing',
        ]);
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

    private function user(string $email): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'password' => Hash::make('password'), 'role' => 'team_manager', 'fcm_token' => "token-$email"]);
    }

    private function match(array $attributes = [], ?User $awayManager = null): GameMatch
    {
        return GameMatch::create($attributes + [
            'competition_id' => $this->competition->id,
            'home_team_id'   => Team::create(['manager_id' => $this->homeManager->id, 'name' => 'Les Lions'])->id,
            'away_team_id'   => Team::create(['manager_id' => ($awayManager ?? $this->awayManager)->id, 'name' => 'Les Aigles'])->id,
            'match_date'     => '2026-11-07', 'match_time' => '16:00', 'week_number' => 1, 'day_of_week' => 6,
            'round_type'     => 'group', 'status' => 'scheduled',
        ]);
    }

    private function run_at(string $datetime): void
    {
        $this->at($datetime);
        $this->artisan('matches:send-reminders')->assertSuccessful();
    }

    public function test_rappel_de_la_veille_puis_rappel_avant_le_match(): void
    {
        $match = $this->match();

        $this->run_at('2026-11-06 17:55:00');
        $this->assertSame([], $this->pushes);

        $this->run_at('2026-11-06 18:00:00');
        $this->assertCount(2, $this->pushes);
        $this->assertEqualsCanonicalizing(['token-home@test.com', 'token-away@test.com'], array_column($this->pushes, 0));

        [, $title, $body, $data] = $this->pushes[0];
        $notification = AppNotification::where('user_id', $this->homeManager->id)->sole();
        $this->assertSame('Match demain', $title);
        $this->assertSame('Les Lions contre Les Aigles, samedi 7 novembre à 16h00.', $body);
        $this->assertSame([
            'type' => 'match_reminder', 'notification_id' => $notification->id,
            'competition_id' => $this->competition->id, 'match_id' => $match->id,
        ], $data);
        $this->assertSame('match_reminder', $notification->type);
        $this->assertSame(['competition_id' => $this->competition->id, 'match_id' => $match->id], $notification->data);

        $this->pushes = [];
        $this->run_at('2026-11-07 13:55:00');
        $this->assertSame([], $this->pushes);

        $this->run_at('2026-11-07 14:00:00');
        $this->assertCount(2, $this->pushes);
        $this->assertSame('Ton match approche', $this->pushes[0][1]);
        $this->assertSame('Les Lions contre Les Aigles, samedi 7 novembre à 16h00.', $this->pushes[0][2]);
    }

    public function test_pas_de_doublon(): void
    {
        $match = $this->match();

        $this->run_at('2026-11-06 18:00:00');
        $this->run_at('2026-11-06 18:05:00');
        $this->run_at('2026-11-06 23:55:00');
        $this->assertCount(2, $this->pushes);

        $this->run_at('2026-11-07 14:00:00');
        $this->run_at('2026-11-07 14:05:00');
        $this->assertCount(4, $this->pushes);
        $this->assertSame(4, AppNotification::where('type', 'match_reminder')->count());
        $this->assertNotNull($match->fresh()->reminder_day_sent_at);
        $this->assertNotNull($match->fresh()->reminder_soon_sent_at);
    }

    public function test_rappel_renvoye_apres_un_changement_d_horaire(): void
    {
        $match = $this->match();
        $this->run_at('2026-11-06 18:00:00');
        $this->run_at('2026-11-07 14:00:00');
        $this->assertCount(4, $this->pushes);

        // Une sauvegarde sans changement réel d'horaire garde la mémoire des envois
        $match->fresh()->update(['match_time' => '16:00', 'match_date' => '2026-11-07']);
        $this->assertNotNull($match->fresh()->reminder_day_sent_at);

        // Match repoussé d'une semaine
        $match->fresh()->update(['match_date' => '2026-11-14']);
        $this->assertNull($match->fresh()->reminder_day_sent_at);
        $this->assertNull($match->fresh()->reminder_soon_sent_at);

        $this->pushes = [];
        $this->run_at('2026-11-13 18:00:00');
        $this->assertCount(2, $this->pushes);
        $this->assertSame('Les Lions contre Les Aigles, samedi 14 novembre à 16h00.', $this->pushes[0][2]);

        // Heure seule : même chose
        $match->fresh()->update(['match_time' => '18:00']);
        $this->assertNull($match->fresh()->reminder_day_sent_at);
    }

    public function test_pas_de_rappel_pour_un_match_reporte_commence_joue_ou_passe(): void
    {
        foreach (['postponed', 'ongoing', 'played'] as $status) {
            $this->match(['status' => $status]);
        }
        $this->match(['match_date' => '2026-11-06', 'match_time' => '16:00']);

        $this->run_at('2026-11-06 18:00:00');
        $this->run_at('2026-11-07 14:00:00');

        $this->assertSame([], $this->pushes);
        $this->assertSame(0, GameMatch::whereNotNull('reminder_day_sent_at')->orWhereNotNull('reminder_soon_sent_at')->count());
    }

    public function test_rappel_de_la_veille_manque_pas_rattrape_le_jour_du_match(): void
    {
        $match = $this->match();

        $this->run_at('2026-11-07 09:00:00');
        $this->assertSame([], $this->pushes);
        $this->assertNull($match->fresh()->reminder_day_sent_at);

        $this->run_at('2026-11-07 15:00:00');
        $this->assertCount(2, $this->pushes);
        $this->assertSame('Ton match approche', $this->pushes[0][1]);
    }

    public function test_match_cree_apres_18h_la_veille(): void
    {
        $this->at('2026-11-06 20:00:00');
        $this->match();

        $this->run_at('2026-11-06 20:05:00');
        $this->assertCount(2, $this->pushes);
        $this->assertSame('Match demain', $this->pushes[0][1]);
    }

    public function test_match_tot_le_matin_un_seul_rappel_a_la_fois(): void
    {
        // 00h30 : à 22h30 la veille, on est déjà dans les 2 dernières heures
        $this->match(['match_time' => '00:30']);

        $this->run_at('2026-11-06 18:00:00');
        $this->assertSame('Match demain', $this->pushes[0][1]);

        $this->pushes = [];
        $this->run_at('2026-11-06 22:30:00');
        $this->assertCount(2, $this->pushes);
        $this->assertSame('Ton match approche', $this->pushes[0][1]);
    }

    public function test_manager_des_deux_equipes_recoit_un_seul_rappel(): void
    {
        $this->match([], $this->homeManager);

        $this->run_at('2026-11-06 18:00:00');

        $this->assertCount(1, $this->pushes);
        $this->assertSame(1, AppNotification::where('user_id', $this->homeManager->id)->count());
    }

    public function test_pas_de_rappel_pour_un_tournoi_termine(): void
    {
        $this->match();
        $this->competition->update(['status' => 'finished']);

        $this->run_at('2026-11-06 18:00:00');

        $this->assertSame([], $this->pushes);
    }
}
