<?php

namespace Tests\Feature;

use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\SmsSender;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\FakesSms;
use Tests\TestCase;

/**
 * Numéro de téléphone (normalisation, validation), codes par SMS et limites qui protègent le budget SMS.
 */
class PhoneAuthTest extends TestCase
{
    use RefreshDatabase, FakesSms;

    private const PHONE = '+22670123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->fakeSms();
    }

    private function register(array $overrides = [])
    {
        return $this->postJson('/api/v1/auth/register', $overrides + ['name' => 'Awa', 'phone' => '70 12 34 56', 'pin' => '2580', 'role' => 'team_manager']);
    }

    private function verifiedUser(string $phone = self::PHONE): User
    {
        return User::forceCreate(['name' => 'A', 'phone' => $phone, 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'organizer']);
    }

    // ── Numéro de téléphone ───────────────────────────────────

    public function test_normalisation_des_numeros(): void
    {
        foreach (['70 12 34 56', '70123456', '+22670123456', '0022670123456', '+226 70 12 34 56', '70.12.34.56', '70-12-34-56', '22670123456', ' 70 12 34 56 '] as $input) {
            $this->assertSame(self::PHONE, PhoneNumber::normalize($input), $input);
        }
        $this->assertSame('+22605123456', PhoneNumber::normalize('05 12 34 56'));
        $this->assertSame('+22661234567', PhoneNumber::normalize('61234567'));
        $this->assertSame('+22650123456', PhoneNumber::normalize('0022650123456'));

        foreach (['', 'abc', '70 12 34 5', '701234567', '80123456', '20123456', '+2267012345', '+226801234567', '+22680123456', '70 12 34 5a'] as $input) {
            $this->assertSame(['phone' => null, 'error' => PhoneNumber::INVALID], PhoneNumber::parse($input), $input);
        }
        foreach (['+33612345678', '0033612345678', '+22370123456'] as $input) {
            $this->assertSame(['phone' => null, 'error' => PhoneNumber::COUNTRY_NOT_ALLOWED], PhoneNumber::parse($input), $input);
        }

        $this->assertSame('+226 70 •• •• 56', PhoneNumber::mask(self::PHONE));
    }

    public function test_numeros_invalides_refuses_par_champ_sans_sms(): void
    {
        $this->register(['phone' => '80 12 34 56'])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath('errors.phone.0', 'Numéro de téléphone invalide. Exemple : 70 12 34 56.');
        $this->register(['phone' => '+33612345678'])->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Seuls les numéros de ces pays sont acceptés : Burkina Faso.');
        $this->register(['phone' => null])->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Le numéro de téléphone est obligatoire.');
        $this->register(['phone' => ['70123456']])->assertStatus(422)->assertJsonValidationErrors('phone');

        foreach (['/api/v1/auth/login', '/api/v1/auth/resend-verification', '/api/v1/auth/forgot-password', '/api/v1/auth/verify-device', '/api/v1/auth/verify-phone', '/api/v1/auth/verify-reset-code', '/api/v1/auth/reset-password', '/api/v1/auth/resend-device-code'] as $route) {
            $this->postJson($route, ['phone' => '123'])->assertStatus(422)
                ->assertJsonPath('errors.phone.0', 'Numéro de téléphone invalide. Exemple : 70 12 34 56.');
        }

        $this->assertSmsCount(0);
        $this->assertSame(0, SmsMessage::count());
    }

    // ── Inscription ───────────────────────────────────────────

    public function test_inscription_un_seul_sms_une_fois_les_donnees_valides(): void
    {
        // Données invalides : aucun SMS, aucun compte
        $this->register(['pin' => '1111'])->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->register(['name' => ''])->assertStatus(422);
        $this->assertSmsCount(0);
        $this->assertSame(0, User::count());

        $response = $this->register()->assertCreated()
            ->assertJsonPath('message', 'Inscription réussie. Un code a été envoyé au +226 70 •• •• 56');
        $this->assertSame([
            'id', 'name', 'phone', 'phone_verified_at', 'email', 'role', 'has_pin', 'must_change_pin', 'created_at',
        ], array_keys($response->json('user')));
        $response->assertJsonPath('user.phone', self::PHONE)
            ->assertJsonPath('user.phone_verified_at', null)
            ->assertJsonPath('user.email', null);

        $this->assertSmsCount(1);
        $this->assertSame(self::PHONE, $this->sms[0][0]);
        $code = $this->lastSmsCode();
        $this->assertSame("Maracana : votre code est $code. Valable 15 min. Ne le partagez pas.", $this->sms[0][1]);
        $this->assertLessThanOrEqual(160, strlen($this->sms[0][1]));
        $this->assertTrue(mb_check_encoding($this->sms[0][1], 'ASCII'));
        $this->assertTrue(Hash::check($code, User::sole()->phone_verification_code)); // stocké hashé

        // Même numéro sous une autre forme : déjà utilisé
        $this->register(['phone' => '0022670123456'])->assertStatus(422)
            ->assertJsonPath('errors.phone.0', 'Ce numéro est déjà utilisé.');
        $this->assertSmsCount(1);

        $session = $this->postJson('/api/v1/auth/verify-phone', ['phone' => '70123456', 'code' => $code, 'device_name' => 'Tecno Spark'])->assertOk();
        $session->assertJsonPath('message', 'Numéro vérifié avec succès.')->assertJsonPath('user.phone', self::PHONE);
        $this->assertNotNull($session->json('user.phone_verified_at'));
        $this->assertSmsCount(1);
    }

    public function test_inscription_annulee_si_le_sms_est_refuse(): void
    {
        config(['sms.daily_limit' => 0]);

        $this->register()->assertStatus(503)->assertJsonPath('code', 'sms_unavailable');

        $this->assertSame(0, User::count());
        $this->assertSmsCount(0);
    }

    // ── Compte non vérifié ────────────────────────────────────

    public function test_connexion_d_un_compte_non_verifie_sans_sms(): void
    {
        $this->register()->assertCreated();
        $this->travel(10)->minutes();

        foreach (range(1, 3) as $ignored) {
            $this->postJson('/api/v1/auth/login', ['phone' => self::PHONE, 'pin' => '2580', 'device_name' => 'Pixel 8'])->assertStatus(403)
                ->assertExactJson(['success' => false, 'code' => 'phone_not_verified', 'message' => 'Numéro non vérifié. Demandez un code pour le vérifier.']);
        }
        $this->assertSmsCount(1); // celui de l'inscription

        // Le renvoi se fait uniquement à la demande
        $this->postJson('/api/v1/auth/resend-verification', ['phone' => self::PHONE])->assertOk()
            ->assertJsonPath('message', 'Un nouveau code a été envoyé au +226 70 •• •• 56');
        $this->assertSmsCount(2);

        $this->postJson('/api/v1/auth/resend-verification', ['phone' => '+22660000000'])->assertStatus(404)->assertJsonPath('code', 'account_not_found');
        $this->postJson('/api/v1/auth/verify-phone', ['phone' => self::PHONE, 'code' => $this->lastSmsCode(), 'device_name' => 'Pixel 8'])->assertOk();
        $this->postJson('/api/v1/auth/resend-verification', ['phone' => self::PHONE])->assertStatus(400)->assertJsonPath('code', 'already_verified');
        $this->assertSmsCount(2);
    }

    // ── Limites ───────────────────────────────────────────────

    public function test_delai_de_2_minutes_puis_limite_de_3_sms_par_jour(): void
    {
        $this->register()->assertCreated(); // SMS 1

        $resend = fn () => $this->postJson('/api/v1/auth/resend-verification', ['phone' => self::PHONE]);

        $resend()->assertStatus(429)->assertExactJson([
            'success' => false, 'code' => 'too_many_requests',
            'message' => 'Patientez 120 secondes avant de demander un nouveau code.', 'retry_after' => 120,
        ])->assertHeader('Retry-After', 120);
        $this->travel(90)->seconds();
        $resend()->assertStatus(429)->assertJsonPath('retry_after', 30);
        $this->travel(30)->seconds();
        $resend()->assertOk(); // SMS 2

        $this->travel(2)->hours();
        $resend()->assertOk(); // SMS 3

        // 4e SMS dans les 24 h : refusé jusqu'à ce que le 1er sorte de la fenêtre
        $this->travel(1)->hours();
        $resend()->assertStatus(429)->assertExactJson([
            'success' => false, 'code' => 'sms_limit_reached',
            'message' => 'Nombre maximum de SMS atteint pour ce numéro (3 par 24 h). Réessayez plus tard.',
            'retry_after' => 86400 - 120 - 3 * 3600,
        ]);
        $this->assertSmsCount(3);

        // Tous motifs confondus : le code oublié est aussi bloqué
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => self::PHONE])->assertStatus(429)->assertJsonPath('code', 'sms_limit_reached');

        $this->travel(86400 - 120 - 3 * 3600)->seconds();
        $resend()->assertOk();
        $this->assertSmsCount(4);
    }

    public function test_code_oublie_meme_reponse_pour_un_numero_inconnu(): void
    {
        $this->verifiedUser();
        $unknown = '+22660000000';

        $known = $this->postJson('/api/v1/auth/forgot-password', ['phone' => '70 12 34 56'])->assertOk();
        $other = $this->postJson('/api/v1/auth/forgot-password', ['phone' => '60 00 00 00'])->assertOk();

        $this->assertSame('Si un compte existe pour le +226 70 •• •• 56, un code lui a été envoyé par SMS.', $known->json('message'));
        $this->assertSame('Si un compte existe pour le +226 60 •• •• 00, un code lui a été envoyé par SMS.', $other->json('message'));
        $this->assertSame(array_keys($known->json()), array_keys($other->json()));

        // Un seul SMS envoyé, mais les deux demandes sont comptées
        $this->assertSmsCount(1);
        $this->assertSame(self::PHONE, $this->sms[0][0]);
        $this->assertSame(SmsMessage::SKIPPED, SmsMessage::where('phone', $unknown)->value('status'));

        // Limites identiques : rien ne distingue un numéro sans compte
        foreach ([self::PHONE, $unknown] as $phone) {
            $this->postJson('/api/v1/auth/forgot-password', ['phone' => $phone])->assertStatus(429)
                ->assertJsonPath('code', 'too_many_requests')->assertJsonPath('retry_after', 120);
        }
        foreach ([1, 2] as $ignored) {
            $this->travel(120)->seconds();
            foreach ([self::PHONE, $unknown] as $phone) {
                $this->postJson('/api/v1/auth/forgot-password', ['phone' => $phone])->assertOk();
            }
        }
        $this->travel(120)->seconds();
        foreach ([self::PHONE, $unknown] as $phone) {
            $this->postJson('/api/v1/auth/forgot-password', ['phone' => $phone])->assertStatus(429)->assertJsonPath('code', 'sms_limit_reached');
        }
        $this->assertSmsCount(3);
    }

    public function test_plafond_global_par_jour(): void
    {
        config(['sms.daily_limit' => 2]);
        $this->verifiedUser('+22670000001');
        $this->verifiedUser('+22670000002');
        $this->verifiedUser('+22670000003');

        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '+22670000001'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '+22670000002'])->assertOk();

        Log::spy();
        foreach (['+22670000003', '+22660000000'] as $phone) {
            $this->postJson('/api/v1/auth/forgot-password', ['phone' => $phone])->assertStatus(503)->assertExactJson([
                'success' => false, 'code' => 'sms_unavailable',
                'message' => 'Envoi de SMS momentanément indisponible. Réessayez plus tard.',
            ]);
        }
        Log::shouldHaveReceived('critical')->once();
        $this->assertSmsCount(2);

        // Le lendemain, les envois reprennent
        $this->travelTo(now()->addDay()->startOfDay());
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '+22670000003'])->assertOk();
        $this->assertSmsCount(3);
    }

    public function test_limite_par_adresse_ip(): void
    {
        config(['sms.per_ip_per_hour' => 2]);

        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '+22660000001'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '+22660000002'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '+22660000003'])->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests')->assertJsonPath('retry_after', 3600);

        // Une autre connexion n'est pas bloquée
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/v1/auth/forgot-password', ['phone' => '+22660000003'])->assertOk();
    }

    // ── Pilote et commande ────────────────────────────────────

    public function test_le_pilote_log_n_envoie_rien(): void
    {
        Http::fake();
        Log::spy();
        $this->app->forgetInstance(SmsSender::class);
        config(['sms.driver' => 'log']);
        $this->verifiedUser();

        $this->assertInstanceOf(LogSmsSender::class, app(SmsSender::class));
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => self::PHONE])->assertOk();

        Http::assertNothingSent();
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message) => (bool) preg_match('/^SMS non envoyé \(pilote log\) → \+22670123456 : Maracana : votre code est \d{6}\. Valable 15 min\. Ne le partagez pas\.$/', $message)
        )->once();
    }

    public function test_commande_set_phone_pour_un_compte_existant(): void
    {
        $user = User::forceCreate(['name' => 'Ancien', 'email' => 'ancien@test.com', 'role' => 'organizer', 'pin_hash' => Hash::make('2580')]);
        $this->verifiedUser('+22660000000');

        $this->artisan('users:set-phone', ['email' => 'inconnu@test.com', 'phone' => '70123456'])->assertFailed();
        $this->artisan('users:set-phone', ['email' => 'ancien@test.com', 'phone' => '80123456'])->assertFailed();
        $this->artisan('users:set-phone', ['email' => 'ancien@test.com', 'phone' => '60 00 00 00'])->assertFailed(); // déjà utilisé
        $this->assertNull($user->fresh()->phone);

        $this->artisan('users:set-phone', ['email' => 'ancien@test.com', 'phone' => '70 12 34 56'])
            ->expectsOutput('ancien@test.com → +22670123456 (vérifié)')->assertSuccessful();
        $this->assertSame(self::PHONE, $user->fresh()->phone);
        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertSmsCount(0);

        // Il se connecte par son numéro : nouveau téléphone, un seul SMS
        $this->postJson('/api/v1/auth/login', ['phone' => self::PHONE, 'pin' => '2580', 'device_name' => 'Pixel 8'])
            ->assertStatus(403)->assertJsonPath('code', 'device_verification_required');
        $this->assertSmsCount(1);
    }

    public function test_reinitialisation_verifie_aussi_le_numero(): void
    {
        $this->register()->assertCreated();
        $this->travel(120)->seconds();

        $this->postJson('/api/v1/auth/forgot-password', ['phone' => self::PHONE])->assertOk();
        $this->postJson('/api/v1/auth/reset-password', ['phone' => self::PHONE, 'code' => $this->lastSmsCode(), 'pin' => '1357', 'device_name' => 'Pixel 8'])->assertOk();

        $this->assertNotNull(User::sole()->phone_verified_at);
    }
}
