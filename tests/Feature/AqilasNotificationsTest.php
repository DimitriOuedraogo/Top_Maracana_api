<?php

namespace Tests\Feature;

use App\Jobs\NotifyMatchCaptains;
use App\Exceptions\Aqilas\InsufficientCreditException;
use App\Jobs\NotifyMatchReminder;
use App\Jobs\SendSms;
use App\Services\Sms\SmsSender;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchGoal;
use App\Models\MatchResult;
use App\Models\SmsLog;
use App\Models\Team;
use App\Models\User;
use App\Notifications\ConvocationMatch;
use App\Notifications\RappelVeilleMatch;
use App\Notifications\ResultatMatch;
use App\Services\FcmService;
use App\Support\SmsText;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * SMS par AQILAS : codes de vérification, notifications aux managers, suivi des statuts et du crédit.
 * Toutes les requêtes sont simulées (Http::fake) : aucun vrai SMS ne part.
 */
class AqilasNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://www.aqilas.com/api/v1';

    private Team $home;
    private Team $away;
    private GameMatch $match;

    private mixed $smsResponse = null;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));
        Carbon::setTestNow('2026-11-20 18:00:00');
        CarbonImmutable::setTestNow('2026-11-20 18:00:00');
        config(['services.aqilas' => [
            'token' => 'jeton-de-test', 'base_url' => self::BASE, 'sender_id' => 'MARACANA', 'timeout' => 15, 'credit_alert_threshold' => 5000,
        ]]);
        // Réponse de POST /sms, modifiable par un test
        Http::fake([self::BASE . '/sms' => fn () => $this->smsResponse
            ?? Http::response(['success' => true, 'message' => 'SMS ENVOYÉS', 'bulk_id' => 'bulk-1', 'cost' => 25, 'currency' => 'XOF'])]);

        $organizer = $this->user('+22670000009', 'organizer');
        $competition = Competition::create(['organizer_id' => $organizer->id, 'name' => 'Maracana de Ouaga', 'location' => 'Stade municipal',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 3, 'status' => 'ongoing']);
        $this->home = Team::create(['manager_id' => $this->user('+22670000001', 'team_manager')->id, 'name' => 'Les Lions']);
        $this->away = Team::create(['manager_id' => $this->user('+22670000002', 'team_manager')->id, 'name' => 'Les Aigles']);
        $this->match = $this->createMatch('2026-11-21', '16:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function user(string $phone, string $role): User
    {
        return User::forceCreate(['name' => $phone, 'phone' => $phone, 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => $role]);
    }

    private function createMatch(string $date, string $time, string $status = 'scheduled'): GameMatch
    {
        return GameMatch::create(['competition_id' => Competition::sole()->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'match_date' => $date, 'match_time' => $time, 'week_number' => 1, 'day_of_week' => 6, 'round_type' => 'group', 'status' => $status]);
    }

    /** Textes envoyés à AQILAS */
    private function sentTexts(): array
    {
        return Http::recorded()->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => $r->url() === self::BASE . '/sms')
            ->map(fn (Request $r) => [$r['to'][0], $r['text']])->values()->all();
    }

    // ── Codes de vérification ─────────────────────────────────

    public function test_code_de_verification_envoye_par_aqilas_et_masque_dans_la_trace(): void
    {
        config(['sms.driver' => 'aqilas']);

        $this->postJson('/api/v1/auth/register', ['name' => 'Awa', 'phone' => '76 12 34 56', 'pin' => '2580'])->assertCreated();

        [[$to, $text]] = $this->sentTexts();
        $this->assertSame('+22676123456', $to);
        $this->assertMatchesRegularExpression('/^Maracana : votre code est \d{6}\. Valable 15 min\. Ne le partagez pas\.$/', $text);

        $log = SmsLog::sole();
        $this->assertSame('Maracana : votre code est ••••••. Valable 15 min. Ne le partagez pas.', $log->text); // jamais le code en clair
        $this->assertSame(['code', 'bulk-1', '25.00', 'XOF', SmsLog::PENDING, 1], [$log->type, $log->bulk_id, $log->cost, $log->currency, $log->status, $log->segments]);
        $this->assertNotNull($log->sent_at);
    }

    public function test_echec_aqilas_trace_et_journalise(): void
    {
        config(['sms.driver' => 'aqilas']);
        $this->smsResponse = Http::response(['success' => false, 'message' => 'Credit insuffisant!'], 400);
        Log::spy();

        // En production le job échoue dans la file (une seule tentative) ; ici il est exécuté directement
        $this->assertThrows(
            fn () => (new SendSms('+22676123456', 'Maracana : votre code est 123456. Valable 15 min. Ne le partagez pas.'))->handle(app(SmsSender::class)),
            InsufficientCreditException::class
        );

        $log = SmsLog::sole();
        $this->assertSame(SmsLog::FAILED, $log->status);
        $this->assertSame('Maracana : votre code est ••••••. Valable 15 min. Ne le partagez pas.', $log->text);
        $this->assertStringContainsString('crédit insuffisant', $log->error);
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => $message === 'SMS AQILAS non envoyé');
    }

    // ── Notifications ─────────────────────────────────────────

    public function test_canal_aqilas_avec_notify_sur_une_equipe(): void
    {
        $this->home->notify(new ConvocationMatch($this->match));

        $this->assertSame([['+22670000001', 'Maracana de Ouaga : Les Lions vs Les Aigles le sam 21/11 à 16h00, Stade municipal. Soyez là 30 min avant.']], $this->sentTexts());

        $log = SmsLog::sole();
        $this->assertSame('convocation', $log->type);
        $this->assertTrue($log->smsable->is($this->match)); // lien polymorphe vers le match
    }

    public function test_textes_un_seul_sms_meme_avec_des_noms_longs(): void
    {
        Competition::sole()->update(['name' => 'Grand Maracana de la Fête Nationale 2026', 'location' => 'Stade du 4 Août de Ouagadougou, tribune Est']);
        $this->home->update(['name' => 'Association Sportive des Forêts']);
        $this->away->update(['name' => 'Union Sportive Garçons Réunis']);
        $match = $this->match->fresh();
        $next = $this->createMatch('2026-11-28', '18:00');
        MatchResult::create(['match_id' => $match->id, 'home_score' => 1, 'away_score' => 1, 'home_penalty_score' => 4, 'away_penalty_score' => 3]);
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $this->home->id, 'minute' => 10]);
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $this->away->id, 'minute' => 20]);
        $match->update(['status' => 'played']);

        foreach ([new ConvocationMatch($match), new RappelVeilleMatch($match), new ResultatMatch($match)] as $notification) {
            $text = $notification->toAqilas($this->home->fresh());
            $this->assertTrue(SmsText::isGsm7($text), $text);
            $this->assertLessThanOrEqual(160, SmsText::length($text), $text);
            $this->assertSame(1, SmsText::segments($text), $text);
        }

        $this->assertSame(
            'Grand Maracana de la Fete Nat. : Association Sportiv. 1-1 Union Sportive Garc. (tab 4-3). Prochain match : sam 28/11 à 18h00.',
            (new ResultatMatch($match))->toAqilas($this->home->fresh())
        );
        $this->assertSame($next->id, GameMatch::where('match_date', '2026-11-28')->value('id'));
    }

    public function test_notifications_sms_desactivees_par_defaut(): void
    {
        $this->artisan('matches:send-reminders')->assertSuccessful(); // veille à 18h : rappel push
        NotifyMatchCaptains::dispatchSync($this->match->id, NotifyMatchCaptains::MATCH_RESULT);

        $this->assertGreaterThan(0, AppNotification::count()); // les push partent
        $this->assertSame([], $this->sentTexts());          // aucun SMS
        $this->assertSame(0, SmsLog::count());
    }

    public function test_rappel_de_la_veille_et_resultat_par_sms_une_fois_actives(): void
    {
        config(['sms.notifications.reminder' => true, 'sms.notifications.result' => true]);

        $this->artisan('matches:send-reminders')->assertSuccessful();
        $this->assertSame([
            ['+22670000001', 'Rappel : demain à 16h00, Les Lions vs Les Aigles (Maracana de Ouaga). Bonne chance !'],
            ['+22670000002', 'Rappel : demain à 16h00, Les Lions vs Les Aigles (Maracana de Ouaga). Bonne chance !'],
        ], $this->sentTexts());

        // Le rappel 2 h avant reste push uniquement
        Carbon::setTestNow('2026-11-21 14:00:00');
        CarbonImmutable::setTestNow('2026-11-21 14:00:00');
        $this->artisan('matches:send-reminders')->assertSuccessful();
        $this->assertCount(2, $this->sentTexts());

        MatchGoal::create(['match_id' => $this->match->id, 'team_id' => $this->home->id, 'minute' => 10]);
        $this->match->update(['status' => 'played']);
        NotifyMatchCaptains::dispatchSync($this->match->id, NotifyMatchCaptains::MATCH_RESULT);
        $this->assertSame(['+22670000001', 'Maracana de Ouaga : Les Lions 1-0 Les Aigles.'], $this->sentTexts()[2]);
        $this->assertSame(['reminder', 'reminder', 'result', 'result'], SmsLog::orderBy('id')->pluck('type')->all());
    }

    // ── Suivi ─────────────────────────────────────────────────

    public function test_mise_a_jour_des_statuts_en_attente(): void
    {
        foreach (['+22670000001' => 'bulk-a', '+22670000002' => 'bulk-a', '+22670000003' => 'bulk-b'] as $to => $bulk) {
            SmsLog::create(['type' => 'convocation', 'recipient' => $to, 'text' => 'x', 'bulk_id' => $bulk, 'status' => SmsLog::PENDING, 'sent_at' => now()->subHour()]);
        }
        SmsLog::create(['type' => 'convocation', 'recipient' => '+22670000004', 'text' => 'x', 'bulk_id' => 'bulk-old', 'status' => SmsLog::PENDING, 'sent_at' => now()->subDays(3)]);

        Http::fake([
            self::BASE . '/sms/bulk-a' => Http::response([
                ['id' => '1', 'to' => '+22670000001', 'updated_at' => '2026-11-20 17:10:00', 'send_at' => '2026-11-20 17:00:00', 'status' => 'DELIVERY_SUCCESS'],
                ['id' => '2', 'to' => '+22670000002', 'updated_at' => '2026-11-20 17:10:00', 'send_at' => '2026-11-20 17:00:00', 'status' => 'DELIVERY_FAILED'],
            ]),
            self::BASE . '/sms/bulk-b' => Http::response([['id' => '3', 'to' => '+22670000003', 'updated_at' => null, 'send_at' => '2026-11-20 17:00:00', 'status' => 'PENDING']]),
        ]);

        $this->artisan('aqilas:sync-statuses')->assertSuccessful();

        $this->assertSame(
            [[SmsLog::DELIVERED, 'DELIVERY_SUCCESS'], [SmsLog::FAILED, 'DELIVERY_FAILED'], [SmsLog::PENDING, 'PENDING'], [SmsLog::PENDING, null]],
            SmsLog::orderBy('id')->get()->map(fn ($l) => [$l->status, $l->provider_status])->all()
        );
        $this->assertNotNull(SmsLog::where('recipient', '+22670000001')->value('delivered_at'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'bulk-old')); // plus de 48 h : ignoré
    }

    public function test_credit_et_alerte_sous_le_seuil_une_fois_par_jour(): void
    {
        $admin = $this->user('+22670000010', 'admin');
        Http::fake([self::BASE . '/credit' => Http::sequence()
            ->push(['success' => true, 'credit' => 12800, 'currency' => 'XOF'])
            ->push(['success' => true, 'credit' => 3200, 'currency' => 'XOF'])
            ->push(['success' => true, 'credit' => 3100, 'currency' => 'XOF']),
        ]);
        Log::spy();

        $this->artisan('aqilas:credit')->expectsOutput('Crédit AQILAS : 12 800 XOF')->assertSuccessful();
        $this->assertSame(0, AppNotification::where('type', 'sms_credit_low')->count());

        $this->artisan('aqilas:credit')->expectsOutput('Crédit AQILAS : 3 200 XOF')->assertSuccessful();
        $this->artisan('aqilas:credit')->assertSuccessful();

        $alert = AppNotification::where('type', 'sms_credit_low')->sole(); // une seule alerte dans la journée
        $this->assertSame($admin->id, $alert->user_id);
        $this->assertSame('Crédit SMS AQILAS bas : 3 200 XOF (seuil 5 000 XOF). Rechargez le compte.', $alert->body);
        Log::shouldHaveReceived('critical')->once();
    }
}
