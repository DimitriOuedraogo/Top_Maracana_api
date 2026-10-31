<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Protection des codes à 6 chiffres et des routes d'authentification :
 * limite de requêtes (429) et invalidation du code après 5 erreurs.
 */
class AuthProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function unverifiedUser(string $code = '123456'): User
    {
        return User::forceCreate([
            'name' => 'Nouveau', 'email' => 'nouveau@test.com', 'pin_hash' => Hash::make('2580'),
            'role' => 'team_manager',
            'email_verification_code' => $code, 'email_verification_expires_at' => now()->addMinutes(10),
        ]);
    }

    private function verify(string $code)
    {
        return $this->postJson('/api/auth/verify-email', ['email' => 'nouveau@test.com', 'code' => $code, 'device_name' => 'Pixel 8']);
    }

    public function test_cinq_codes_incorrects_invalident_le_code(): void
    {
        $user = $this->unverifiedUser('123456');

        foreach ([4, 3, 2, 1] as $remaining) {
            $this->verify('000000')->assertStatus(400)
                ->assertJsonPath('message', "Code incorrect. Il vous reste $remaining essai(s).");
        }

        $this->verify('000000')->assertStatus(400)
            ->assertJsonPath('message', 'Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.');
        $this->assertNull($user->fresh()->email_verification_code);

        // Même le bon code ne marche plus : il faut en demander un nouveau
        $this->travel(61)->seconds();
        $this->verify('123456')->assertStatus(400)
            ->assertJsonPath('message', 'Aucun code valide. Demandez un nouveau code.');

        $this->postJson('/api/auth/resend-verification', ['email' => 'nouveau@test.com'])->assertOk();
        $this->verify($user->fresh()->email_verification_code)->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_un_nouveau_code_remet_le_compteur_a_zero(): void
    {
        $user = $this->unverifiedUser();

        for ($i = 0; $i < 4; $i++) {
            $this->verify('000000');
        }

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/resend-verification', ['email' => 'nouveau@test.com'])->assertOk();

        $this->verify('000000')->assertJsonPath('message', 'Code incorrect. Il vous reste 4 essai(s).');
        $this->assertNotNull($user->fresh()->email_verification_code);
    }

    public function test_limite_de_requetes_sur_la_saisie_du_code(): void
    {
        $this->unverifiedUser();

        for ($i = 0; $i < 5; $i++) {
            $this->verify('000000')->assertStatus(400);
        }

        $response = $this->verify('123456')->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertHeader('Retry-After');

        $retryAfter = $response->json('retry_after');
        $this->assertIsInt($retryAfter);
        $this->assertSame("Trop de tentatives. Réessayez dans $retryAfter secondes.", $response->json('message'));
    }

    public function test_limite_de_connexion_par_email(): void
    {
        $login = fn (string $email) => $this->postJson('/api/auth/login', ['email' => $email, 'pin' => '2580', 'device_name' => 'Pixel 8']);

        for ($i = 0; $i < 5; $i++) {
            $login('inconnu@test.com')->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
        }
        $login('inconnu@test.com')->assertStatus(429)->assertJsonPath('code', 'too_many_requests');

        // Un autre e-mail depuis la même adresse IP n'est pas bloqué
        $login('b@test.com')->assertStatus(401);

        // Une minute plus tard, la limite est levée
        $this->travel(61)->seconds();
        $login('inconnu@test.com')->assertStatus(401);
    }

    public function test_envoi_de_codes_par_email_limite(): void
    {
        $this->unverifiedUser();

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/resend-verification', ['email' => 'nouveau@test.com'])->assertOk();
        }
        $this->postJson('/api/auth/resend-verification', ['email' => 'nouveau@test.com'])->assertStatus(429);

        Mail::assertSentCount(3);
    }

    public function test_code_de_reinitialisation_invalide_apres_cinq_erreurs(): void
    {
        $user = User::forceCreate([
            'name' => 'A', 'email' => 'a@test.com', 'pin_hash' => Hash::make('2580'),
            'role' => 'organizer', 'email_verified_at' => now(),
            'password_reset_code' => '654321', 'password_reset_expires_at' => now()->addMinutes(10),
        ]);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/auth/verify-reset-code', ['email' => 'a@test.com', 'code' => '000000'])->assertStatus(400);
        }
        // La 5e erreur passe par reset-password : même compteur
        $this->postJson('/api/auth/reset-password', [
            'email' => 'a@test.com', 'code' => '000000',
            'pin' => '1357', 'device_name' => 'Pixel 8',
        ])->assertJsonPath('message', 'Trop de codes incorrects : ce code a été invalidé. Demandez-en un nouveau.');

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/reset-password', [
            'email' => 'a@test.com', 'code' => '654321',
            'pin' => '1357', 'device_name' => 'Pixel 8',
        ])->assertStatus(400)->assertJsonPath('message', 'Aucun code valide. Veuillez refaire une demande.');

        $this->assertTrue(Hash::check('2580', $user->fresh()->pin_hash));
    }
}
