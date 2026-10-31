<?php

namespace Tests\Feature;

use App\Mail\DeviceCodeMail;
use App\Mail\ResetPasswordMail;
use App\Mail\ResetPinMail;
use App\Mail\VerifyEmailMail;
use App\Models\Competition;
use App\Models\User;
use App\Models\UserDevice;
use App\Rules\StrongPin;
use App\Services\SecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Connexion par e-mail + code secret, vérification d'un nouveau téléphone,
 * empreinte (jeton d'appareil) et confirmation des actions sensibles.
 */
class PinAndDeviceTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    /** Route protégée de test : un id inconnu donne 404 une fois la confirmation passée */
    private const PROTECTED = '/api/competitions/00000000-0000-0000-0000-000000000000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['security.confirm_actions' => true]);
        Mail::fake();
        $this->organizer = $this->user('orga@test.com', 'organizer');
    }

    private function user(string $email, string $role, string $pin = '2580'): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'pin_hash' => Hash::make($pin), 'role' => $role, 'email_verified_at' => now()]);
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

    private function login(string $pin, ?string $deviceToken = null, string $email = 'orga@test.com')
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', ['email' => $email, 'pin' => $pin, 'device_token' => $deviceToken, 'device_name' => 'Pixel 8']);
    }

    private function confirm(array $headers)
    {
        return $this->deleteJson(self::PROTECTED, [], $this->as($this->organizer, $headers));
    }

    /** Dernier code à 6 chiffres envoyé par ce type d'e-mail */
    private function sentCode(string $mailable): string
    {
        $code = null;
        Mail::assertSent($mailable, function ($mail) use (&$code) {
            $code = $mail->code;
            return true;
        });

        return $code;
    }

    private function assertSession($response, User $user): void
    {
        $response->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in', 'device_token', 'device_id', 'user' => ['id', 'email', 'role', 'has_pin', 'must_change_pin']])
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.has_pin', true);
        $this->assertGreaterThanOrEqual(64, strlen($response->json('device_token')));
    }

    // ── Inscription ───────────────────────────────────────────

    public function test_codes_trop_faciles(): void
    {
        foreach (['0000', '1111', '9999', '1234', '0123', '6789', '4321', '9876', '3210'] as $pin) {
            $this->assertTrue(StrongPin::isWeak($pin), $pin);
        }
        foreach (['2580', '1357', '1243', '9870', '0001'] as $pin) {
            $this->assertFalse(StrongPin::isWeak($pin), $pin);
        }
    }

    public function test_inscription_avec_un_code_secret_puis_verification_de_l_e_mail(): void
    {
        $body = ['name' => 'Awa', 'email' => 'awa@test.com', 'role' => 'team_manager'];

        // Refus sur d'autres adresses (inscription limitée à 3 par e-mail et par 10 minutes)
        $this->postJson('/api/auth/register', ['email' => 'faible@test.com', 'pin' => '1111'] + $body)->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath('errors.pin.0', 'Ce code secret est trop facile à deviner : évitez les chiffres identiques et les suites (1234, 4321…).');
        $this->postJson('/api/auth/register', ['email' => 'court@test.com', 'pin' => '12a'] + $body)->assertStatus(422)
            ->assertJsonPath('errors.pin.0', 'Le code secret doit contenir exactement 4 chiffres.');
        $this->postJson('/api/auth/register', ['email' => 'mdp@test.com', 'password' => 'password123', 'password_confirmation' => 'password123'] + $body)
            ->assertStatus(422)->assertJsonValidationErrors(['pin']); // plus de mot de passe

        $this->postJson('/api/auth/register', $body + ['pin' => '2580'])->assertCreated()->assertJsonPath('user.has_pin', true);
        $user = User::where('email', 'awa@test.com')->sole();
        $this->assertNull($user->password);
        $this->assertTrue(Hash::check('2580', $user->pin_hash));

        // E-mail non vérifié : 403 et nouveau code envoyé (comportement inchangé)
        $this->login('2580', null, 'awa@test.com')->assertStatus(403)->assertJsonPath('code', 'email_not_verified');

        // Vérification de l'e-mail : connecté directement, ce téléphone devient reconnu
        $response = $this->postJson('/api/auth/verify-email', ['email' => 'awa@test.com', 'code' => $this->sentCode(VerifyEmailMail::class), 'device_name' => 'Tecno Spark']);
        $this->assertSession($response, $user);
        $response->assertJsonPath('user.must_change_pin', false);
        $this->assertSame('Tecno Spark', UserDevice::find($response->json('device_id'))->name);

        $this->login('2580', $response->json('device_token'), 'awa@test.com')->assertOk();
    }

    // ── Connexion ─────────────────────────────────────────────

    public function test_connexion_sur_un_telephone_connu_renouvelle_le_jeton(): void
    {
        $token = $this->knownPhone($this->organizer);
        $deviceId = UserDevice::sole()->id;

        $response = $this->login('2580', $token);
        $this->assertSession($response, $this->organizer);
        $response->assertJsonPath('device_id', $deviceId);
        $newToken = $response->json('device_token');
        $this->assertNotSame($token, $newToken);

        // Jeton renouvelé : l'ancien ne vaut plus rien, le nouveau sert à la session suivante
        $this->login('2580', $token)->assertStatus(403)->assertJsonPath('code', 'device_verification_required');
        $this->login('2580', $newToken)->assertOk();
        $this->assertSame(1, UserDevice::count());
    }

    public function test_nouveau_telephone_puis_verify_device(): void
    {
        $this->postJson('/api/auth/verify-device', ['email' => 'orga@test.com', 'code' => '123456', 'device_name' => 'Pixel 8'])
            ->assertStatus(400)->assertJsonPath('code', 'no_pending_code'); // pas de code sans un bon code secret

        // Jeton d'un autre compte : téléphone inconnu pour celui-ci
        $otherToken = $this->knownPhone($this->user('autre@test.com', 'organizer'));
        $this->login('2580', $otherToken)->assertStatus(403)
            ->assertExactJson(['success' => false, 'code' => 'device_verification_required', 'message' => 'Nouveau téléphone : un code a été envoyé à orga@test.com']);
        $code = $this->sentCode(DeviceCodeMail::class);
        $this->assertTrue(Hash::check($code, $this->organizer->fresh()->device_code)); // stocké hashé

        // Relance de la connexion juste après : pas de second e-mail
        $this->login('2580')->assertStatus(403);
        Mail::assertSentCount(1);
        $this->postJson('/api/auth/resend-device-code', ['email' => 'orga@test.com'])->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests')->assertJsonPath('retry_after', 60);

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/verify-device', ['email' => 'orga@test.com', 'code' => $wrong, 'device_name' => 'Pixel 8'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_code')
            ->assertJsonPath('message', 'Code incorrect. Il vous reste 4 essai(s).')
            ->assertJsonPath('attempts_left', 4);

        $response = $this->postJson('/api/auth/verify-device', ['email' => 'orga@test.com', 'code' => $code, 'device_name' => 'Pixel 8']);
        $this->assertSession($response, $this->organizer);
        $this->assertNull($this->organizer->fresh()->device_code); // code à usage unique

        // Ce téléphone est désormais reconnu
        $this->login('2580', $response->json('device_token'))->assertOk();
    }

    public function test_renvoi_du_code_nouveau_telephone_et_expiration(): void
    {
        $this->postJson('/api/auth/resend-device-code', ['email' => 'orga@test.com'])
            ->assertStatus(400)->assertJsonPath('code', 'no_pending_code');

        $this->login('2580')->assertStatus(403);
        $this->travel(61)->seconds();
        $this->postJson('/api/auth/resend-device-code', ['email' => 'orga@test.com'])->assertOk();
        Mail::assertSent(DeviceCodeMail::class, 2);

        $this->travel(11)->minutes();
        $this->postJson('/api/auth/verify-device', ['email' => 'orga@test.com', 'code' => $this->sentCode(DeviceCodeMail::class), 'device_name' => 'Pixel 8'])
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
        $other = $this->knownPhone($this->user('autre@test.com', 'organizer'));
        foreach (range(1, 5) as $ignored) {
            $this->confirm(['X-Confirm-Pin' => '0000']);
        }
        $this->assertNotNull($this->organizer->fresh()->pin_locked_until);

        $this->postJson('/api/auth/forgot-password', ['email' => 'orga@test.com'])->assertOk();
        $this->postJson('/api/auth/verify-reset-code', ['email' => 'orga@test.com', 'code' => $this->sentCode(ResetPasswordMail::class)])->assertOk();
        $this->postJson('/api/auth/reset-password', ['email' => 'orga@test.com', 'code' => $this->sentCode(ResetPasswordMail::class), 'pin' => '1234', 'device_name' => 'Pixel 8'])
            ->assertStatus(422)->assertJsonValidationErrors(['pin']); // code trop facile

        $response = $this->postJson('/api/auth/reset-password', ['email' => 'orga@test.com', 'code' => $this->sentCode(ResetPasswordMail::class), 'pin' => '1357', 'device_name' => 'Pixel 8']);
        $this->assertSession($response, $this->organizer);

        $user = $this->organizer->fresh();
        $this->assertNull($user->pin_locked_until);
        $this->assertSame(0, $user->pin_failed_attempts);
        $this->assertTrue(Hash::check('1357', $user->pin_hash));

        // Autres téléphones révoqués, celui-ci reconnu ; l'autre compte n'est pas touché
        foreach ([$first, $second] as $revoked) {
            $this->postJson('/api/auth/biometric', ['device_token' => $revoked])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        }
        $this->login('1357', $response->json('device_token'))->assertOk();
        $this->postJson('/api/auth/biometric', ['device_token' => $other])->assertOk();
    }

    // ── Changer son code (connecté) ───────────────────────────

    public function test_changer_son_code_avec_un_code_actuel_faux(): void
    {
        $this->postJson('/api/auth/pin', ['current_pin' => '0000', 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(403)
            ->assertJsonPath('code', 'invalid_pin')
            ->assertJsonPath('attempts_left', 4);
        $this->assertSame(1, $this->organizer->fresh()->pin_failed_attempts); // même compteur que la connexion

        $this->postJson('/api/auth/pin', ['current_pin' => '2580', 'pin' => '2580'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.pin.0', 'Le nouveau code secret doit être différent de l\'actuel.');
        $this->postJson('/api/auth/pin', ['current_pin' => '2580', 'pin' => '4321'], $this->as($this->organizer))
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

        $this->postJson('/api/auth/pin', ['current_pin' => '1234', 'pin' => '2580'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('user.must_change_pin', false);
        $this->getJson('/api/auth/me', $this->as($this->organizer))->assertJsonPath('user.must_change_pin', false);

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

        $this->postJson('/api/auth/pin/forgot', [], $this->as($this->organizer))->assertOk();
        $code = $this->sentCode(ResetPinMail::class);
        $this->assertTrue(Hash::check($code, $this->organizer->fresh()->pin_reset_code)); // stocké hashé

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/pin/reset', ['code' => $wrong, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Code incorrect. Il vous reste 4 essai(s).');

        $this->postJson('/api/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('has_pin', true);
        $this->confirm(['X-Confirm-Pin' => '1357'])->assertNotFound(); // débloqué, nouveau code
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(403);

        $this->postJson('/api/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Aucun code valide. Demandez-en un nouveau.');
    }

    // ── Confirmation des actions sensibles ────────────────────

    public function test_428_sans_header_et_confirmation_par_code_secret(): void
    {
        $this->confirm([])->assertStatus(428)
            ->assertJsonPath('code', 'confirmation_required')
            ->assertJsonPath('message', 'Confirmez cette action avec votre code secret ou votre empreinte.');
        $this->putJson('/api/matches/00000000-0000-0000-0000-000000000000/result', [], $this->as($this->organizer))
            ->assertStatus(428)->assertJsonPath('code', 'confirmation_required');

        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Brouillon', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'draft']);
        $this->confirm(['X-Confirm-Pin' => '1111'])->assertStatus(403)->assertJsonPath('code', 'invalid_pin')->assertJsonPath('attempts_left', 4);
        $this->deleteJson("/api/competitions/{$competition->id}", [], $this->as($this->organizer, ['X-Confirm-Pin' => '2580']))->assertOk();
        $this->assertSame(0, $this->organizer->fresh()->pin_failed_attempts); // un bon code remet le compteur à zéro

        // Compte sans code secret (avant la commande de développement)
        $legacy = User::forceCreate(['name' => 'L', 'email' => 'legacy@test.com', 'role' => 'organizer', 'email_verified_at' => now()]);
        $this->deleteJson(self::PROTECTED, [], $this->as($legacy, ['X-Confirm-Pin' => '2580']))->assertStatus(403)->assertJsonPath('code', 'pin_not_set');

        // Interrupteur désactivé (ancienne app) : pas de confirmation exigée
        config(['security.confirm_actions' => false]);
        $this->confirm([])->assertNotFound();
    }

    public function test_jeton_d_appareil_empreinte_confirmation_et_revocation(): void
    {
        $token = $this->knownPhone($this->organizer);

        // Empreinte : même réponse que /auth/login, jeton renouvelé
        $response = $this->postJson('/api/auth/biometric', ['device_token' => $token]);
        $this->assertSession($response, $this->organizer);
        $token = $response->json('device_token');
        $this->assertSame(hash('sha256', $token), UserDevice::sole()->token_hash); // jamais en clair

        // Confirmation par le jeton, uniquement pour son propriétaire
        $this->confirm(['X-Device-Token' => $token])->assertNotFound();
        $this->deleteJson(self::PROTECTED, [], $this->as($this->user('autre@test.com', 'organizer'), ['X-Device-Token' => $token]))
            ->assertStatus(403)->assertJsonPath('code', 'device_invalid');

        // Oublier ce téléphone
        $this->deleteJson('/api/auth/devices/current', [], $this->as($this->organizer, ['X-Device-Token' => $token]))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/biometric', ['device_token' => $token])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        $this->confirm(['X-Device-Token' => $token])->assertStatus(403)->assertJsonPath('code', 'device_invalid');
        $this->login('2580', $token)->assertStatus(403)->assertJsonPath('code', 'device_verification_required');
    }
}
