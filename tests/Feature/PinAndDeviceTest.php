<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use App\Models\UserDevice;
use App\Rules\StrongPin;
use App\Services\SecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\FakesSms;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Connexion par numéro + code secret, vérification d'un nouveau téléphone par SMS,
 * empreinte (jeton d'appareil) et confirmation des actions sensibles.
 */
class PinAndDeviceTest extends TestCase
{
    use RefreshDatabase, FakesSms;

    private const PHONE = '+22670123456';

    private User $organizer;

    /** Route protégée de test : un id inconnu donne 404 une fois la confirmation passée */
    private const PROTECTED = '/api/v1/competitions/00000000-0000-0000-0000-000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['security.confirm_actions' => true]);
        $this->fakeSms();
        $this->organizer = $this->user(self::PHONE, 'organizer');
    }

    private function user(string $phone, string $role, string $pin = '2580'): User
    {
        return User::forceCreate(['name' => $phone, 'phone' => $phone, 'phone_verified_at' => now(), 'pin_hash' => Hash::make($pin), 'role' => $role]);
    }

    private function as(User $user, array $headers = []): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)] + $headers;
    }

    /** Téléphone déjà reconnu pour ce compte : renvoie son device_token */
    private function knownPhone(User $user): string
    {
        return app(SecurityService::class)->startSession($user, null, 'Pixel 8')['device_token'];
    }

    private function login(string $pin, ?string $deviceToken = null, string $phone = self::PHONE)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', ['phone' => $phone, 'pin' => $pin, 'device_token' => $deviceToken, 'device_name' => 'Pixel 8']);
    }

    private function confirm(array $headers)
    {
        return $this->deleteJson(self::PROTECTED, [], $this->as($this->organizer, $headers));
    }

    private function assertSession($response, User $user): void
    {
        $response->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in', 'device_token', 'device_id', 'user' => ['id', 'phone', 'phone_verified_at', 'role', 'has_pin', 'must_change_pin']])
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.has_pin', true);
        $this->assertGreaterThanOrEqual(64, strlen($response->json('device_token')));
    }

    // ── Codes secrets ─────────────────────────────────────────

    public function test_codes_trop_faciles(): void
    {
        foreach (['0000', '1111', '9999', '1234', '0123', '6789', '4321', '9876', '3210'] as $pin) {
            $this->assertTrue(StrongPin::isWeak($pin), $pin);
        }
        foreach (['2580', '1357', '1243', '9870', '0001'] as $pin) {
            $this->assertFalse(StrongPin::isWeak($pin), $pin);
        }
    }

    // ── Connexion ─────────────────────────────────────────────

    public function test_connexion_sur_un_telephone_connu_renouvelle_le_jeton(): void
    {
        $token = $this->knownPhone($this->organizer);
        $deviceId = UserDevice::sole()->id;

        // Le numéro peut être saisi sous n'importe quelle forme acceptée
        $response = $this->login('2580', $token, '70 12 34 56');
        $this->assertSession($response, $this->organizer);
        $response->assertJsonPath('device_id', $deviceId);
        $newToken = $response->json('device_token');
        $this->assertNotSame($token, $newToken);

        // Jeton renouvelé : l'ancien ne vaut plus rien, le nouveau sert à la session suivante
        $this->login('2580', $token)->assertStatus(403)->assertJsonPath('code', 'device_verification_required');
        $this->login('2580', $newToken)->assertOk();
        $this->assertSame(1, UserDevice::count());
    }

    public function test_nouveau_telephone_sms_seulement_avec_le_bon_code_secret(): void
    {
        $this->postJson('/api/v1/auth/verify-device', ['phone' => self::PHONE, 'code' => '123456', 'device_name' => 'Pixel 8'])
            ->assertStatus(400)->assertJsonPath('code', 'no_pending_code'); // pas de code sans un bon code secret

        // Mauvais code secret, numéro inconnu : aucun SMS
        $this->login('0000')->assertStatus(401)->assertJsonPath('code', 'invalid_pin');
        $this->login('2580', null, '+22670999999')->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
        $this->assertSmsCount(0);

        // Jeton d'un autre compte : téléphone inconnu pour celui-ci
        $otherToken = $this->knownPhone($this->user('+22660000000', 'organizer'));
        $this->login('2580', $otherToken)->assertStatus(403)
            ->assertExactJson(['success' => false, 'code' => 'device_verification_required', 'message' => 'Nouveau téléphone : un code a été envoyé au +226 70 •• •• 56']);
        $this->assertSmsCount(1);
        $code = $this->lastSmsCode(self::PHONE);
        $this->assertSame("Maracana : votre code est $code. Valable 15 min. Ne le partagez pas.", $this->sms[0][1]);
        $this->assertTrue(Hash::check($code, $this->organizer->fresh()->device_code)); // stocké hashé

        // Relance de la connexion juste après : pas de second SMS ; renvoi trop tôt refusé
        $this->login('2580')->assertStatus(403);
        $this->assertSmsCount(1);
        $this->postJson('/api/v1/auth/resend-device-code', ['phone' => self::PHONE])->assertStatus(429)
            ->assertExactJson(['success' => false, 'code' => 'too_many_requests', 'message' => 'Patientez 120 secondes avant de demander un nouveau code.', 'retry_after' => 120]);

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/verify-device', ['phone' => self::PHONE, 'code' => $wrong, 'device_name' => 'Pixel 8'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_code')
            ->assertJsonPath('message', 'Code incorrect. Il vous reste 4 essai(s).')
            ->assertJsonPath('attempts_left', 4);

        $response = $this->postJson('/api/v1/auth/verify-device', ['phone' => '70123456', 'code' => $code, 'device_name' => 'Pixel 8']);
        $this->assertSession($response, $this->organizer);
        $this->assertNull($this->organizer->fresh()->device_code); // code à usage unique

        // Ce téléphone est désormais reconnu
        $this->login('2580', $response->json('device_token'))->assertOk();
    }

    public function test_renvoi_du_code_nouveau_telephone_et_expiration_a_15_minutes(): void
    {
        $this->postJson('/api/v1/auth/resend-device-code', ['phone' => self::PHONE])
            ->assertStatus(400)->assertJsonPath('code', 'no_pending_code');

        $this->login('2580')->assertStatus(403);
        $this->travel(120)->seconds();
        $this->postJson('/api/v1/auth/resend-device-code', ['phone' => self::PHONE])->assertOk()
            ->assertJsonPath('message', 'Un nouveau code a été envoyé au +226 70 •• •• 56');
        $this->assertSmsCount(2);

        $code = $this->lastSmsCode();
        $this->travel(14)->minutes();
        $this->travel(59)->seconds();
        $this->postJson('/api/v1/auth/verify-device', ['phone' => self::PHONE, 'code' => $code, 'device_name' => 'Pixel 8'])->assertOk();

        $this->travel(120)->seconds();
        $this->login('2580')->assertStatus(403);
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();
        $this->postJson('/api/v1/auth/verify-device', ['phone' => self::PHONE, 'code' => $this->lastSmsCode(), 'device_name' => 'Pixel 8'])
            ->assertStatus(400)->assertJsonPath('code', 'code_expired');
    }

    public function test_mauvais_code_secret_puis_blocage_au_5e_essai(): void
    {
        $token = $this->knownPhone($this->organizer);

        foreach ([4, 3, 2, 1] as $left) {
            $this->login('0000', $token)->assertStatus(401)
                ->assertJsonPath('code', 'invalid_pin')
                ->assertJsonPath('message', 'Code secret incorrect.')
                ->assertJsonPath('attempts_left', $left);
        }
        $this->login('0000', $token)->assertStatus(423)
            ->assertExactJson(['success' => false, 'code' => 'pin_locked', 'message' => 'Trop d\'essais. Code bloqué.', 'retry_after' => 900]);

        // Bloqué : même le bon code est refusé pendant 15 minutes (et le compteur est partagé avec la confirmation)
        $this->travel(2)->minutes();
        $this->login('2580', $token)->assertStatus(423)->assertJsonPath('retry_after', 780);
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(423);

        $this->travel(14)->minutes();
        $this->login('2580', $token)->assertOk();
    }

    // ── Code secret oublié (non connecté) ─────────────────────

    public function test_reset_session_revocation_des_autres_telephones_et_deblocage(): void
    {
        $first = $this->knownPhone($this->organizer);
        $second = $this->knownPhone($this->organizer);
        $other = $this->knownPhone($this->user('+22660000000', 'organizer'));
        foreach (range(1, 5) as $ignored) {
            $this->confirm(['X-Confirm-Pin' => '0000']);
        }
        $this->assertNotNull($this->organizer->fresh()->pin_locked_until);

        $this->postJson('/api/v1/auth/forgot-password', ['phone' => self::PHONE])->assertOk();
        $code = $this->lastSmsCode(self::PHONE);
        $this->assertTrue(Hash::check($code, $this->organizer->fresh()->password_reset_code)); // stocké hashé

        $this->postJson('/api/v1/auth/verify-reset-code', ['phone' => self::PHONE, 'code' => $code])->assertOk();
        $this->postJson('/api/v1/auth/reset-password', ['phone' => self::PHONE, 'code' => $code, 'pin' => '1234', 'device_name' => 'Pixel 8'])
            ->assertStatus(422)->assertJsonValidationErrors(['pin']); // code trop facile

        $response = $this->postJson('/api/v1/auth/reset-password', ['phone' => self::PHONE, 'code' => $code, 'pin' => '1357', 'device_name' => 'Pixel 8']);
        $this->assertSession($response, $this->organizer);

        $user = $this->organizer->fresh();
        $this->assertNull($user->pin_locked_until);
        $this->assertSame(0, $user->pin_failed_attempts);
        $this->assertTrue(Hash::check('1357', $user->pin_hash));

        // Autres téléphones révoqués, celui-ci reconnu ; l'autre compte n'est pas touché
        foreach ([$first, $second] as $revoked) {
            $this->postJson('/api/v1/auth/biometric', ['device_token' => $revoked])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        }
        $this->login('1357', $response->json('device_token'))->assertOk();
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $other])->assertOk();
    }

    // ── Changer son code (connecté) ───────────────────────────

    public function test_changer_son_code_avec_un_code_actuel_faux(): void
    {
        $this->postJson('/api/v1/auth/pin', ['current_pin' => '0000', 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(403)
            ->assertJsonPath('code', 'invalid_pin')
            ->assertJsonPath('attempts_left', 4);
        $this->assertSame(1, $this->organizer->fresh()->pin_failed_attempts); // même compteur que la connexion

        $this->postJson('/api/v1/auth/pin', ['current_pin' => '2580', 'pin' => '2580'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.pin.0', 'Le nouveau code secret doit être différent de l\'actuel.');
        $this->postJson('/api/v1/auth/pin', ['current_pin' => '2580', 'pin' => '4321'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonValidationErrors(['pin']);
        $this->assertTrue(Hash::check('2580', $this->organizer->fresh()->pin_hash));
    }

    public function test_commande_de_developpement_et_must_change_pin_remis_a_false(): void
    {
        $this->artisan('users:dev-pin')->assertSuccessful();
        $user = $this->organizer->fresh();
        $this->assertTrue($user->must_change_pin);
        $this->assertTrue(Hash::check('1234', $user->pin_hash)); // règle des codes faibles contournée

        $token = $this->knownPhone($this->organizer);
        $this->login('1234', $token)->assertOk()->assertJsonPath('user.must_change_pin', true);

        $this->postJson('/api/v1/auth/pin', ['current_pin' => '1234', 'pin' => '2580'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('user.must_change_pin', false);
        $this->getJson('/api/v1/auth/me', $this->as($this->organizer))->assertJsonPath('user.must_change_pin', false);

        // Jamais en production
        $this->app['env'] = 'production';
        $this->artisan('users:dev-pin')->assertFailed();
        $this->assertFalse($this->organizer->fresh()->must_change_pin);
    }

    // ── Code secret oublié (connecté) ─────────────────────────

    public function test_code_oublie_connecte_puis_reset_debloque(): void
    {
        foreach (range(1, 5) as $ignored) {
            $this->confirm(['X-Confirm-Pin' => '0000']);
        }
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(423);

        $this->postJson('/api/v1/auth/pin/forgot', [], $this->as($this->organizer))->assertOk()
            ->assertJsonPath('message', 'Un code de vérification a été envoyé au +226 70 •• •• 56');
        $code = $this->lastSmsCode(self::PHONE);
        $this->assertTrue(Hash::check($code, $this->organizer->fresh()->pin_reset_code)); // stocké hashé

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/pin/reset', ['code' => $wrong, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Code incorrect. Il vous reste 4 essai(s).');

        $this->postJson('/api/v1/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('has_pin', true);
        $this->confirm(['X-Confirm-Pin' => '1357'])->assertNotFound(); // débloqué, nouveau code
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(403);

        $this->postJson('/api/v1/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Aucun code valide. Demandez-en un nouveau.');

        // Ancien compte sans numéro : aucun SMS possible
        $legacy = User::forceCreate(['name' => 'L', 'email' => 'legacy@test.com', 'role' => 'organizer', 'pin_hash' => Hash::make('2580')]);
        $this->postJson('/api/v1/auth/pin/forgot', [], $this->as($legacy))->assertStatus(422)->assertJsonPath('code', 'phone_missing');
        $this->assertSmsCount(1);
    }

    // ── Confirmation des actions sensibles ────────────────────

    public function test_428_sans_header_et_confirmation_par_code_secret(): void
    {
        $this->confirm([])->assertStatus(428)
            ->assertJsonPath('code', 'confirmation_required')
            ->assertJsonPath('message', 'Confirmez cette action avec votre code secret ou votre empreinte.');
        $this->putJson('/api/v1/matches/00000000-0000-0000-0000-000000000000/result', [], $this->as($this->organizer))
            ->assertStatus(428)->assertJsonPath('code', 'confirmation_required');

        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Brouillon', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'draft']);
        $this->confirm(['X-Confirm-Pin' => '1111'])->assertStatus(403)->assertJsonPath('code', 'invalid_pin')->assertJsonPath('attempts_left', 4);
        $this->deleteJson("/api/v1/competitions/{$competition->id}", [], $this->as($this->organizer, ['X-Confirm-Pin' => '2580']))->assertOk();
        $this->assertSame(0, $this->organizer->fresh()->pin_failed_attempts); // un bon code remet le compteur à zéro

        // Compte sans code secret (avant la commande de développement)
        $legacy = User::forceCreate(['name' => 'L', 'email' => 'legacy@test.com', 'role' => 'organizer']);
        $this->deleteJson(self::PROTECTED, [], $this->as($legacy, ['X-Confirm-Pin' => '2580']))->assertStatus(403)->assertJsonPath('code', 'pin_not_set');

        // Interrupteur désactivé (ancienne app) : pas de confirmation exigée
        config(['security.confirm_actions' => false]);
        $this->confirm([])->assertNotFound();
    }

    public function test_jeton_d_appareil_empreinte_confirmation_et_revocation(): void
    {
        $token = $this->knownPhone($this->organizer);

        // Empreinte : même réponse que /auth/login, jeton renouvelé
        $response = $this->postJson('/api/v1/auth/biometric', ['device_token' => $token]);
        $this->assertSession($response, $this->organizer);
        $token = $response->json('device_token');
        $this->assertSame(hash('sha256', $token), UserDevice::sole()->token_hash); // jamais en clair

        // Confirmation par le jeton, uniquement pour son propriétaire
        $this->confirm(['X-Device-Token' => $token])->assertNotFound();
        $this->deleteJson(self::PROTECTED, [], $this->as($this->user('+22660000000', 'organizer'), ['X-Device-Token' => $token]))
            ->assertStatus(403)->assertJsonPath('code', 'device_invalid');

        // Oublier ce téléphone
        $this->deleteJson('/api/v1/auth/devices/current', [], $this->as($this->organizer, ['X-Device-Token' => $token]))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $token])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        $this->confirm(['X-Device-Token' => $token])->assertStatus(403)->assertJsonPath('code', 'device_invalid');
        $this->login('2580', $token)->assertStatus(403)->assertJsonPath('code', 'device_verification_required');
    }
}
