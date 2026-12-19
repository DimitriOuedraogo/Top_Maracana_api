<?php

namespace Tests\Feature;

use App\Filament\Resources\Competitions\Pages\ListCompetitions;
use App\Filament\Resources\MatchCorrections\Pages\ListMatchCorrections;
use App\Filament\Resources\Matches\Pages\ListMatches;
use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Widgets\AlertsBanner;
use App\Filament\Widgets\Health\FailedJobsTable;
use App\Filament\Widgets\Health\HealthStatsOverview;
use App\Filament\Widgets\Health\SchedulerStatsOverview;
use App\Filament\Widgets\Moderation\TopCorrectors;
use App\Filament\Widgets\RecentActivity;
use App\Jobs\NotifyMatchCaptains;
use App\Jobs\SendSms;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\FailedJob;
use App\Models\GameMatch;
use App\Models\MatchCorrection;
use App\Models\MatchGoal;
use App\Models\Registration;
use App\Models\SmsLog;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use App\Support\SchedulerHeartbeat;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Supervision (santé du système, matchs en direct, activité) et file de modération du tableau de bord.
 */
class AdminSupervisionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $organizer;
    private Team $home;
    private Team $away;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-11-21 16:20:00');
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));

        config(['admin.principal_email' => 'admin@top-maracana.test']); // principal désigné : pas d'alerte « non désigné »
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'phone_verified_at' => now(), 'role' => 'organizer']);
        $this->home = Team::create(['manager_id' => $this->organizer->id, 'name' => 'Les Lions']);
        $this->away = Team::create(['manager_id' => $this->organizer->id, 'name' => 'Les Aigles']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin, 'web');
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

    private function competition(array $attributes = []): Competition
    {
        return Competition::create($attributes + ['organizer_id' => $this->organizer->id, 'name' => 'Maracana de Ouaga', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'ongoing', 'is_verified' => true]);
    }

    private function match(Competition $competition, array $attributes = []): GameMatch
    {
        return GameMatch::create($attributes + ['competition_id' => $competition->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'match_date' => '2026-11-21', 'match_time' => '16:00', 'week_number' => 1, 'day_of_week' => 6, 'round_type' => 'group', 'status' => 'scheduled']);
    }

    /** Vraie tâche sérialisée par la file « database », placée dans failed_jobs */
    private function failedJob(object $job, string $error): FailedJob
    {
        config(['queue.default' => 'database']);
        dispatch($job);
        $row = DB::table('jobs')->latest('id')->first();
        DB::table('jobs')->delete();

        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => $row->queue,
            'payload' => $row->payload, 'exception' => "$error\n#0 trace", 'failed_at' => now()]);

        return FailedJob::latest('id')->first();
    }

    public function test_chaque_page_du_panneau_s_ouvre(): void
    {
        $competition = $this->competition();
        $this->match($competition, ['status' => 'ongoing', 'started_at' => now()->subMinutes(5)]);
        Registration::create(['competition_id' => $competition->id, 'team_id' => $this->home->id, 'status' => 'pending']);

        foreach (['/admin', '/admin/systeme/sante', '/admin/matchs', '/admin/users', "/admin/users/{$this->organizer->id}", '/admin/competitions',
                  '/admin/competitions?tab=to_verify', "/admin/competitions/{$competition->id}", '/admin/registrations', '/admin/corrections',
                  '/admin/systeme/sms', '/admin/admin-actions', '/admin/profile'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    // ── Santé du système ──────────────────────────────────────

    public function test_tout_va_bien(): void
    {
        SchedulerHeartbeat::record('matches:send-reminders');

        Livewire::test(AlertsBanner::class)->assertSee('Tout fonctionne');
        $this->get('/admin/systeme/sante')->assertOk()->assertSee('Santé du système');
        Livewire::test(SchedulerStatsOverview::class)->assertSee('Rappels de match')->assertSee('OK')->assertSee('Désactivée'); // tâches AQILAS sans token
        Livewire::test(FailedJobsTable::class)->assertSee('Aucune tâche en échec');
    }

    public function test_file_bloquee_planificateur_arrete_et_sms_rejetes(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(12)->timestamp, 'created_at' => now()->subMinutes(12)->timestamp]);
        SchedulerHeartbeat::record('matches:send-reminders');
        $this->at('2026-11-21 16:40:00'); // 20 minutes sans rappels
        foreach (['failed', 'failed', 'failed', 'delivered'] as $status) {
            SmsLog::create(['type' => 'code', 'recipient' => '+22670000001', 'text' => 'x', 'status' => $status]);
        }
        $this->competition(['is_verified' => false, 'status' => 'registration_open']);

        Livewire::test(HealthStatsOverview::class)->assertSee('Bloquée')->assertSee('3 / 4')->assertSee('75 %');
        Livewire::test(SchedulerStatsOverview::class)->assertSee('En retard');
        Livewire::test(AlertsBanner::class)
            ->assertSee('File d\'attente bloquée : 1 tâche(s) en attente')
            ->assertSee('Vérifie que queue:work tourne.')
            ->assertSee('Rappels de match : dernier passage')
            ->assertSee('Vérifie que schedule:work tourne.')
            ->assertSee('SMS : 3 sur 4 non remis en 24 h (75 %).')
            ->assertSee('1 tournoi(s) à vérifier.');
    }

    public function test_seuil_d_alerte_sms(): void
    {
        SchedulerHeartbeat::record('matches:send-reminders');
        foreach (['failed', 'failed', 'delivered'] as $status) { // 2 échecs : sous le minimum de 3
            SmsLog::create(['type' => 'code', 'recipient' => '+22670000001', 'text' => 'x', 'status' => $status]);
        }
        Livewire::test(AlertsBanner::class)->assertSee('Tout fonctionne');
    }

    public function test_le_planificateur_enregistre_son_passage(): void
    {
        $this->assertNull(SchedulerHeartbeat::lastRun('matches:send-reminders'));

        $this->at('2026-11-21 16:25:00');
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('2026-11-21 16:25:00', SchedulerHeartbeat::lastRun('matches:send-reminders')->format('Y-m-d H:i:s'));
        $this->assertNull(SchedulerHeartbeat::lastRun('aqilas:credit')); // sans token : non lancée
    }

    public function test_relancer_ou_supprimer_une_tache_en_echec(): void
    {
        $notification = $this->failedJob(new NotifyMatchCaptains('00000000-0000-0000-0000-000000000000', NotifyMatchCaptains::MATCH_RESULT), 'RuntimeException: FCM injoignable');
        $sms = $this->failedJob(new SendSms('+22670000001', 'Maracana : ton code est 123456.'), 'Exception: Crédit AQILAS insuffisant');

        $this->assertSame(['Notification de résultat', 'SMS de code'], [$notification->jobLabel(), $sms->jobLabel()]);

        Livewire::test(FailedJobsTable::class)
            ->assertCanSeeTableRecords([$notification, $sms])
            ->assertSee('RuntimeException: FCM injoignable')
            ->assertTableActionVisible('retry', $notification)
            ->assertTableActionHidden('retry', $sms) // un SMS de code ne se relance jamais
            ->callTableAction('retry', $notification)
            ->assertNotified('Tâche remise dans la file d\'attente.');

        $this->assertNull(FailedJob::find($notification->id));
        $this->assertSame(1, DB::table('jobs')->count()); // remise dans la file

        Livewire::test(FailedJobsTable::class)->callTableAction('delete', $sms)->assertNotified('Tâche supprimée.');
        $this->assertSame(0, FailedJob::count());

        $this->assertSame(['job_retried', 'job_deleted'], AdminAction::orderBy('id')->pluck('action')->all());
        $this->assertSame(SendSms::class, AdminAction::where('action', 'job_deleted')->value('details')['job']);
    }

    // ── Direct ────────────────────────────────────────────────

    public function test_matchs_en_direct_du_jour_et_en_retard(): void
    {
        $competition = $this->competition();
        $live = $this->match($competition, ['status' => 'ongoing', 'started_at' => now()->subMinutes(12)]);
        MatchGoal::create(['match_id' => $live->id, 'team_id' => $this->home->id, 'minute' => 5]);
        $late = $this->match($competition, ['match_time' => '15:30']);           // 50 minutes de retard
        $upcoming = $this->match($competition, ['match_time' => '18:00']);
        $tomorrow = $this->match($competition, ['match_date' => '2026-11-22']);

        // Version 1 de l'app (par défaut) : onglet « Résultats à saisir » ouvert, avec le match en retard
        Livewire::test(ListMatches::class)
            ->assertSee('Résultats à saisir')->assertDontSee('En direct')
            ->assertCanSeeTableRecords([$late])->assertCanNotSeeTableRecords([$live, $upcoming, $tomorrow]);

        // Version 2 : onglet par défaut « En direct », s'il y a des matchs en cours
        config(['admin.live_mode' => true]);
        Livewire::test(ListMatches::class)
            ->assertCanSeeTableRecords([$live])->assertCanNotSeeTableRecords([$late, $upcoming])
            ->assertSee('1 - 0')->assertSee("13'");

        Livewire::test(ListMatches::class)->set('activeTab', 'today')
            ->assertCanSeeTableRecords([$live, $late, $upcoming])->assertCanNotSeeTableRecords([$tomorrow])
            ->assertSee('RÉSULTAT À SAISIR');
    }

    public function test_activite_recente(): void
    {
        $this->at('2026-11-21 16:21:00');
        $competition = $this->competition(['name' => 'Coupe du Kadiogo']);
        $this->at('2026-11-21 16:22:00');
        Registration::create(['competition_id' => $competition->id, 'team_id' => $this->home->id, 'status' => 'pending']);
        $this->at('2026-11-21 16:25:00');
        $match = $this->match($competition, ['status' => 'played']);
        $this->at('2026-11-21 16:30:00');
        MatchCorrection::create(['match_id' => $match->id, 'user_id' => $this->organizer->id, 'action' => 'result_replaced', 'event' => [], 'score_before' => ['home' => 1, 'away' => 0], 'score_after' => ['home' => 0, 'away' => 1]]);

        Livewire::test(RecentActivity::class)
            ->assertSeeInOrder(['Résultat corrigé par Orga', 'Match terminé : Les Lions 0-0 Les Aigles', 'Équipe inscrite : Les Lions à Coupe du Kadiogo',
                'Tournoi créé : Coupe du Kadiogo', 'Nouvel utilisateur : Orga']);
    }

    // ── Modération ────────────────────────────────────────────

    public function test_tournois_a_verifier(): void
    {
        $free = $this->competition(['name' => 'Gratuit', 'is_verified' => false, 'status' => 'registration_open', 'registration_fee' => 0]);
        $paid = $this->competition(['name' => 'Payant', 'is_verified' => false, 'status' => 'registration_open', 'registration_fee' => 10000]);
        $verified = $this->competition(['name' => 'Vérifié']);
        $draft = $this->competition(['name' => 'Brouillon', 'is_verified' => false, 'status' => 'draft']);
        $hidden = tap($this->competition(['name' => 'Masqué', 'is_verified' => false]))->forceFill(['hidden_at' => now()])->save();
        $hidden = Competition::where('name', 'Masqué')->sole();

        Livewire::test(ListCompetitions::class)->set('activeTab', 'to_verify')
            ->assertCanSeeTableRecords([$paid, $free], inOrder: true) // frais d'inscription d'abord
            ->assertCanNotSeeTableRecords([$verified, $draft, $hidden]);

        $this->assertSame('2', \App\Filament\Resources\Competitions\CompetitionResource::getNavigationBadge());
    }

    public function test_inscriptions_en_attente_depuis_longtemps(): void
    {
        $competition = $this->competition();
        $old = Registration::create(['competition_id' => $competition->id, 'team_id' => $this->home->id, 'status' => 'pending']);
        $old->forceFill(['created_at' => now()->subDays(5)])->save();
        $recent = Registration::create(['competition_id' => $competition->id, 'team_id' => $this->away->id, 'status' => 'pending']);

        Livewire::test(ListRegistrations::class)->set('activeTab', 'stale')
            ->assertCanSeeTableRecords([$old])->assertCanNotSeeTableRecords([$recent]);
        Livewire::test(ListRegistrations::class)->set('activeTab', 'pending')->assertCanSeeTableRecords([$old, $recent]);
    }

    public function test_corrections_de_resultats_et_organisateurs_qui_corrigent_le_plus(): void
    {
        $match = $this->match($this->competition(), ['status' => 'played']);
        $other = User::forceCreate(['name' => 'Autre orga', 'phone' => '+22670000002', 'role' => 'organizer']);
        $correct = fn (User $user, array $before, array $after, ?string $at = null) => tap(MatchCorrection::create(['match_id' => $match->id, 'user_id' => $user->id,
            'action' => 'result_replaced', 'event' => [], 'score_before' => $before, 'score_after' => $after]), fn ($c) => $at && $c->forceFill(['created_at' => $at])->save());

        $changed = $correct($this->organizer, ['home' => 1, 'away' => 0], ['home' => 0, 'away' => 1]);
        $correct($this->organizer, ['home' => 0, 'away' => 1], ['home' => 0, 'away' => 2]);
        $correct($this->organizer, ['home' => 0, 'away' => 2], ['home' => 0, 'away' => 2]);
        $correct($other, ['home' => 2, 'away' => 2], ['home' => 3, 'away' => 2]);
        $correct($other, ['home' => 1, 'away' => 1], ['home' => 2, 'away' => 1], '2026-09-01 10:00:00'); // plus de 30 jours

        Livewire::test(ListMatchCorrections::class)->assertCanSeeTableRecords([$changed])->assertSee('1 - 0  →  0 - 1');

        Livewire::test(TopCorrectors::class)
            ->assertCanSeeTableRecords([$this->organizer, $other], inOrder: true)
            ->assertTableColumnStateSet('corrections_30d', 3, $this->organizer)
            ->assertTableColumnStateSet('score_changes_30d', 2, $this->organizer)
            ->assertTableColumnStateSet('corrections_30d', 1, $other);
    }
}
