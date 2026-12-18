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

    /** Téléphone sur lequel ce compte s'est déjà connecté (empreinte non activée) : renvoie son device_token */
    private function knownPhone(User $user): string
    {
        return app(SecurityService::class)->startSession($user, null, 'Pixel 8')['device_token'];
    }

    /** Téléphone où l'empreinte est activée : renvoie son device_token */
    private function biometricPhone(User $user): string
    {
        return app(SecurityService::class)->enableBiometric($user, null, 'Pixel 8')['device_token'];
    }

    private function enableBiometric(array $body, array $headers, ?User $user = null)
    {
        return $this->postJson('/api/v1/auth/biometric/enable', $body + ['device_name' => 'Pixel 8'], $this->as($user ?? $this->organizer, $headers));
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

        // Jeton renouvelé : le nouveau garde le même appareil ; l'ancien ne le désigne plus (nouvel appareil)
        $this->login('2580', $newToken)->assertOk()->assertJsonPath('device_id', $deviceId);
        $this->assertNotSame($deviceId, $this->login('2580', $token)->assertOk()->json('device_id'));
        $this->assertSame(2, UserDevice::count());
    }

    public function test_nouveau_telephone_session_directe_sans_sms(): void
    {
        // Mauvais code secret, numéro inconnu : refusés
        $this->login('0000')->assertStatus(401)->assertJsonPath('code', 'invalid_pin');
        $this->login('2580', null, '+22670999999')->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');

        // Téléphone jamais vu : session directe, nouvel appareil sans empreinte
        $response = $this->login('2580');
        $this->assertSession($response, $this->organizer);
        $response->assertJsonMissingPath('code');
        $this->assertFalse(UserDevice::findActive($response->json('device_token'))->hasBiometric());

        // Jeton d'un autre compte : ignoré, nouvel appareil pour ce compte ; celui de l'autre compte n'est pas touché
        $other = $this->user('+22660000000', 'organizer');
        $otherToken = $this->biometricPhone($other);
        $response = $this->login('2580', $otherToken);
        $this->assertSession($response, $this->organizer);
        $this->assertSame($this->organizer->id, UserDevice::find($response->json('device_id'))->user_id);
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $otherToken])->assertOk()->assertJsonPath('user.id', $other->id);

        // Aucun SMS envoyé par la connexion ; les anciennes routes du code « nouveau téléphone » n'existent plus
        $this->assertSmsCount(0);
        $this->postJson('/api/v1/auth/verify-device', ['phone' => self::PHONE, 'code' => '123456', 'device_name' => 'Pixel 8'])->assertNotFound();
        $this->postJson('/api/v1/auth/resend-device-code', ['phone' => self::PHONE])->assertNotFound();
    }

    public function test_la_connexion_conserve_le_reglage_empreinte_de_l_appareil(): void
    {
        $token = $this->biometricPhone($this->organizer);

        // Empreinte activée : la connexion par code secret la garde
        $token = $this->login('2580', $token)->assertOk()->json('device_token');
        $device = UserDevice::sole();
        $this->assertTrue($device->fresh()->hasBiometric());
        $token = $this->postJson('/api/v1/auth/biometric', ['device_token' => $token])->assertOk()->json('device_token');

        // Empreinte retirée : la connexion par code secret ne la réactive pas
        $device->update(['biometric_enabled_at' => null]);
        $this->login('2580', $token)->assertOk()->assertJsonPath('device_id', $device->id);
        $this->assertFalse($device->fresh()->hasBiometric());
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
        $first = $this->biometricPhone($this->organizer);
        $second = $this->biometricPhone($this->organizer);
        $other = $this->biometricPhone($this->user('+22660000000', 'organizer'));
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

        // Maracana publié : le code secret reste exigé pour le supprimer (un brouillon, lui, n'en demande pas)
        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Publié', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open']);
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

    public function test_empreinte_activee_seulement_avec_le_code_secret(): void
    {
        // Téléphone connecté par code secret : empreinte pas encore activée
        $token = $this->knownPhone($this->organizer);
        $deviceId = UserDevice::sole()->id;
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $token])->assertStatus(401)
            ->assertExactJson(['success' => false, 'code' => 'device_invalid', 'message' => 'Empreinte non activée sur ce téléphone : connectez-vous avec votre code secret.']);
        $this->confirm(['X-Device-Token' => $token])->assertStatus(403)->assertJsonPath('code', 'device_invalid');

        // Code secret obligatoire, même sans confirmation des actions ; l'empreinte ne peut pas activer l'empreinte
        config(['security.confirm_actions' => false]);
        $this->enableBiometric(['device_token' => $token], [])->assertStatus(428)->assertJsonPath('code', 'confirmation_required');
        $this->enableBiometric(['device_token' => $token], ['X-Device-Token' => $token])->assertStatus(428)->assertJsonPath('code', 'confirmation_required');
        $this->enableBiometric(['device_token' => $token], ['X-Confirm-Pin' => '0000'])->assertStatus(403)
            ->assertJsonPath('code', 'invalid_pin')->assertJsonPath('attempts_left', 4);
        $this->enableBiometric(['device_name' => ''], ['X-Confirm-Pin' => '2580'])->assertStatus(422)->assertJsonValidationErrors('device_name');
        $this->assertFalse(UserDevice::find($deviceId)->hasBiometric());
        config(['security.confirm_actions' => true]);

        // Bon code : même appareil, jeton renouvelé
        $response = $this->enableBiometric(['device_token' => $token], ['X-Confirm-Pin' => '2580'])->assertOk()
            ->assertJsonPath('device_id', $deviceId)->assertJsonPath('message', 'Empreinte activée sur ce téléphone.');
        $token = $response->json('device_token');
        $this->assertSame(1, UserDevice::count());
        $this->assertSame(0, $this->organizer->fresh()->pin_failed_attempts); // un bon code remet le compteur à zéro

        // Connexion par empreinte : même réponse que /auth/login, jeton renouvelé, jamais stocké en clair
        $response = $this->postJson('/api/v1/auth/biometric', ['device_token' => $token]);
        $this->assertSession($response, $this->organizer);
        $token = $response->json('device_token');
        $this->assertSame(hash('sha256', $token), UserDevice::sole()->token_hash);

        // Confirmation des actions par l'empreinte, uniquement pour son propriétaire
        $this->confirm(['X-Device-Token' => $token])->assertNotFound();
        $other = $this->user('+22660000000', 'organizer');
        $this->deleteJson(self::PROTECTED, [], $this->as($other, ['X-Device-Token' => $token]))
            ->assertStatus(403)->assertJsonPath('code', 'device_invalid');

        // Sans jeton, ou avec celui d'un autre compte : nouvel appareil (une minute plus tard : 5 essais par minute)
        $this->travel(61)->seconds();
        $this->assertNotSame($deviceId, $this->enableBiometric([], ['X-Confirm-Pin' => '2580'])->assertOk()->json('device_id'));
        $this->assertNotSame($deviceId, $this->enableBiometric(['device_token' => $token], ['X-Confirm-Pin' => '2580'], $other)->assertOk()->json('device_id'));
        $this->assertTrue(UserDevice::find($deviceId)->hasBiometric());
    }

    public function test_retirer_l_empreinte_et_oublier_le_telephone(): void
    {
        $token = $this->biometricPhone($this->organizer);
        $otherToken = $this->biometricPhone($this->user('+22660000000', 'organizer'));

        // Jeton inconnu ou d'un autre compte : 204 sans effet
        $this->deleteJson('/api/v1/auth/biometric', ['device_token' => 'inconnu'], $this->as($this->organizer))->assertNoContent();
        $this->deleteJson('/api/v1/auth/biometric', ['device_token' => $otherToken], $this->as($this->organizer))->assertNoContent();
        $this->deleteJson('/api/v1/auth/biometric', [], $this->as($this->organizer))->assertStatus(422);
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $otherToken])->assertOk();

        // Empreinte retirée : plus de connexion ni de confirmation par l'empreinte ; le code secret marche toujours
        $this->deleteJson('/api/v1/auth/biometric', ['device_token' => $token], $this->as($this->organizer))->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $token])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        $this->confirm(['X-Device-Token' => $token])->assertStatus(403)->assertJsonPath('code', 'device_invalid');
        $token = $this->login('2580', $token)->assertOk()->json('device_token');

        // Oublier ce téléphone : le jeton ne vaut plus rien, la connexion par code secret crée un nouvel appareil
        $response = $this->enableBiometric(['device_token' => $token], ['X-Confirm-Pin' => '2580'])->assertOk();
        [$token, $deviceId] = [$response->json('device_token'), $response->json('device_id')];
        $this->deleteJson('/api/v1/auth/devices/current', [], $this->as($this->organizer, ['X-Device-Token' => $token]))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $token])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        $this->assertNotSame($deviceId, $this->login('2580', $token)->assertOk()->json('device_id'));
    }
}
