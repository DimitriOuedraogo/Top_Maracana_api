<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\FakesSms;
use Tests\TestCase;

/**
 * Protection des codes à 6 chiffres et des routes d'authentification :
 * limite de requêtes (429) et invalidation du code après 5 erreurs.
 */
class AuthProtectionTest extends TestCase
{
    use RefreshDatabase, FakesSms;

    private const PHONE = '+22670123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->fakeSms();
    }

    private function unverifiedUser(string $code = '123456'): User
    {
        return User::forceCreate([
            'name' => 'Nouveau', 'phone' => self::PHONE, 'pin_hash' => Hash::make('2580'),
            'role' => 'team_manager',
            'phone_verification_code' => Hash::make($code), 'phone_verification_expires_at' => now()->addMinutes(15),
        ]);
    }

    private function verify(string $code)
    {
        return $this->postJson('/api/v1/auth/verify-phone', ['phone' => self::PHONE, 'code' => $code, 'device_name' => 'Pixel 8']);
    }

    public function test_cinq_codes_incorrects_invalident_le_code(): void
    {
        $user = $this->unverifiedUser('123456');

        foreach ([4, 3, 2, 1] as $remaining) {
            $this->verify('000000')->assertStatus(400)
                ->assertJsonPath('code', 'invalid_code')
                ->assertJsonPath('message', "Code incorrect. Il vous reste $remaining essai(s).");
        }

        $this->verify('000000')->assertStatus(400)
            ->assertJsonPath('code', 'code_invalidated')
            ->assertJsonPath('message', 'Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.');
        $this->assertNull($user->fresh()->phone_verification_code);

        // Même le bon code ne marche plus : il faut en demander un nouveau
        $this->travel(61)->seconds();
        $this->verify('123456')->assertStatus(400)
            ->assertJsonPath('code', 'no_pending_code')
            ->assertJsonPath('message', 'Aucun code valide. Demandez un nouveau code.');

        $this->postJson('/api/v1/auth/resend-verification', ['phone' => self::PHONE])->assertOk();
        $this->verify($this->lastSmsCode())->assertOk()->assertJsonPath('user.phone', self::PHONE);
        $this->assertNotNull($user->fresh()->phone_verified_at);
    }

    public function test_un_nouveau_code_remet_le_compteur_a_zero(): void
    {
        $user = $this->unverifiedUser();

        for ($i = 0; $i < 4; $i++) {
            $this->verify('000000');
        }

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/resend-verification', ['phone' => self::PHONE])->assertOk();

        $this->verify('000000')->assertJsonPath('message', 'Code incorrect. Il vous reste 4 essai(s).');
        $this->assertNotNull($user->fresh()->phone_verification_code);
    }

    public function test_limite_de_requetes_sur_la_saisie_du_code(): void
    {
        $this->unverifiedUser();

        for ($i = 0; $i < 5; $i++) {
            $this->verify('000000')->assertStatus(400);
        }

        $response = $this->verify('123456')->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'too_many_requests')
            ->assertHeader('Retry-After');

        $retryAfter = $response->json('retry_after');
        $this->assertIsInt($retryAfter);
        $this->assertSame("Trop de tentatives. Réessayez dans $retryAfter secondes.", $response->json('message'));
    }

    public function test_limite_de_connexion_par_numero(): void
    {
        $login = fn (string $phone) => $this->postJson('/api/v1/auth/login', ['phone' => $phone, 'pin' => '2580', 'device_name' => 'Pixel 8']);

        for ($i = 0; $i < 5; $i++) {
            // Formes différentes du même numéro : même compteur
            $login($i % 2 ? '70 99 99 99' : '+22670999999')->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
        }
        $login('70999999')->assertStatus(429)->assertJsonPath('code', 'too_many_requests');

        // Un autre numéro depuis la même adresse IP n'est pas bloqué
        $login('70888888')->assertStatus(401);

        // Une minute plus tard, la limite est levée
        $this->travel(61)->seconds();
        $login('70999999')->assertStatus(401);
        $this->assertSmsCount(0);
    }

    public function test_code_de_reinitialisation_invalide_apres_cinq_erreurs(): void
    {
        $user = User::forceCreate([
            'name' => 'A', 'phone' => self::PHONE, 'pin_hash' => Hash::make('2580'),
            'role' => 'organizer', 'phone_verified_at' => now(),
            'password_reset_code' => Hash::make('654321'), 'password_reset_expires_at' => now()->addMinutes(15),
        ]);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/verify-reset-code', ['phone' => self::PHONE, 'code' => '000000'])->assertStatus(400);
        }
        // La 5e erreur passe par reset-password : même compteur
        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => self::PHONE, 'code' => '000000',
            'pin' => '1357', 'device_name' => 'Pixel 8',
        ])->assertJsonPath('code', 'code_invalidated');

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => self::PHONE, 'code' => '654321',
            'pin' => '1357', 'device_name' => 'Pixel 8',
        ])->assertStatus(400)->assertJsonPath('code', 'no_pending_code');

        $this->assertTrue(Hash::check('2580', $user->fresh()->pin_hash));
    }
}
