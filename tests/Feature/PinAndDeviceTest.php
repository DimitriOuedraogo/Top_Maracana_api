<?php

namespace Tests\Feature;

use App\Mail\ResetPinMail;
use App\Models\Competition;
use App\Models\User;
use App\Models\UserDevice;
use App\Rules\StrongPin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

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

    private function user(string $email, string $role): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role, 'email_verified_at' => now()]);
    }

    private function as(User $user, array $headers = []): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)] + $headers;
    }

    private function withPin(string $pin = '2580'): void
    {
        $this->postJson('/api/auth/pin', ['pin' => $pin, 'password' => 'password'], $this->as($this->organizer))->assertOk();
    }

    private function confirm(array $headers)
    {
        return $this->deleteJson(self::PROTECTED, [], $this->as($this->organizer, $headers));
    }

    private function device(User $user): string
    {
        return $this->postJson('/api/auth/devices', ['password' => 'password', 'device_name' => 'Pixel 8'], $this->as($user))
            ->assertCreated()->json('device_token');
    }

    // ── Code secret ───────────────────────────────────────────

    public function test_codes_trop_faciles(): void
    {
        foreach (['0000', '1111', '9999', '1234', '0123', '6789', '4321', '9876', '3210'] as $pin) {
            $this->assertTrue(StrongPin::isWeak($pin), $pin);
        }
        foreach (['2580', '1357', '1243', '9870', '0001'] as $pin) {
            $this->assertFalse(StrongPin::isWeak($pin), $pin);
        }
    }

    public function test_creation_du_code_secret(): void
    {
        $this->getJson('/api/auth/me', $this->as($this->organizer))->assertJsonPath('user.has_pin', false);

        $this->postJson('/api/auth/pin', ['pin' => '1234', 'password' => 'password'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.pin.0', 'Ce code secret est trop facile à deviner : évitez les chiffres identiques et les suites (1234, 4321…).');
        $this->postJson('/api/auth/pin', ['pin' => '12a', 'password' => 'password'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.pin.0', 'Le code secret doit contenir exactement 4 chiffres.');
        $this->postJson('/api/auth/pin', ['pin' => '2580', 'password' => 'mauvais'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.password.0', 'Mot de passe incorrect.');
        $this->assertNull($this->organizer->fresh()->pin_hash);

        $this->postJson('/api/auth/pin', ['pin' => '2580', 'password' => 'password'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('has_pin', true);

        $hash = $this->organizer->fresh()->pin_hash;
        $this->assertNotSame('2580', $hash);
        $this->assertTrue(Hash::check('2580', $hash));
        $this->getJson('/api/auth/me', $this->as($this->organizer))->assertJsonPath('user.has_pin', true);
        $this->postJson('/api/auth/login', ['email' => 'orga@test.com', 'password' => 'password'])->assertJsonPath('user.has_pin', true);
    }

    // ── Confirmation des actions sensibles ────────────────────

    public function test_428_sans_header_et_403_sans_code_secret(): void
    {
        $this->confirm([])->assertStatus(428)
            ->assertJsonPath('code', 'confirmation_required')
            ->assertJsonPath('message', 'Confirmez cette action avec votre code secret ou votre empreinte.');
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(403)->assertJsonPath('code', 'pin_not_set');

        // Les autres routes protégées aussi
        $this->putJson('/api/matches/00000000-0000-0000-0000-000000000000/result', [], $this->as($this->organizer))
            ->assertStatus(428)->assertJsonPath('code', 'confirmation_required');
        $this->patchJson('/api/registrations/00000000-0000-0000-0000-000000000000/approve', [], $this->as($this->organizer))
            ->assertStatus(428);

        // Interrupteur désactivé (ancienne app) : pas de confirmation exigée
        config(['security.confirm_actions' => false]);
        $this->confirm([])->assertNotFound();
    }

    public function test_bon_code_passe_et_mauvais_code_bloque_apres_5_erreurs(): void
    {
        $this->withPin();
        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Brouillon', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'draft']);

        $this->deleteJson("/api/competitions/{$competition->id}", [], $this->as($this->organizer, ['X-Confirm-Pin' => '2580']))->assertOk();
        $this->assertNull(Competition::find($competition->id));

        // Un bon code remet le compteur à zéro
        $this->confirm(['X-Confirm-Pin' => '1111'])->assertStatus(403)->assertJsonPath('attempts_left', 4);
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertNotFound();
        $this->assertSame(0, $this->organizer->fresh()->pin_failed_attempts);

        foreach ([4, 3, 2, 1] as $left) {
            $this->confirm(['X-Confirm-Pin' => '0000'])->assertStatus(403)
                ->assertJsonPath('code', 'invalid_pin')
                ->assertJsonPath('message', 'Code secret incorrect.')
                ->assertJsonPath('attempts_left', $left);
        }
        $this->confirm(['X-Confirm-Pin' => '0000'])->assertStatus(423)
            ->assertExactJson(['success' => false, 'code' => 'pin_locked', 'message' => 'Trop d\'essais. Code bloqué.', 'retry_after' => 900]);

        // Bloqué : même le bon code est refusé, jusqu'à la fin des 15 minutes
        $this->travel(10)->minutes();
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(423)->assertJsonPath('retry_after', 300);
        $this->travel(6)->minutes();
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertNotFound();
    }

    public function test_code_oublie_puis_reset_debloque(): void
    {
        $this->withPin();
        foreach (range(1, 5) as $i) {
            $this->confirm(['X-Confirm-Pin' => '0000']);
        }
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(423);

        $this->postJson('/api/auth/pin/forgot', [], $this->as($this->organizer))->assertOk();
        $code = null;
        Mail::assertSent(ResetPinMail::class, function (ResetPinMail $mail) use (&$code) {
            $code = $mail->code;
            return $mail->hasTo('orga@test.com');
        });
        // Code e-mail stocké hashé
        $this->assertNotSame($code, $this->organizer->fresh()->pin_reset_code);
        $this->assertTrue(Hash::check($code, $this->organizer->fresh()->pin_reset_code));

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/pin/reset', ['code' => $wrong, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Code incorrect. Il vous reste 4 essai(s).');

        $this->postJson('/api/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('has_pin', true);
        $this->assertSame(0, $this->organizer->fresh()->pin_failed_attempts);
        $this->confirm(['X-Confirm-Pin' => '1357'])->assertNotFound(); // débloqué, nouveau code
        $this->confirm(['X-Confirm-Pin' => '2580'])->assertStatus(403);  // l'ancien ne marche plus

        // Code e-mail déjà utilisé, puis expiré
        $this->postJson('/api/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Aucun code valide. Demandez-en un nouveau.');
    }

    public function test_code_e_mail_expire(): void
    {
        $this->postJson('/api/auth/pin/forgot', [], $this->as($this->organizer))->assertOk();
        $code = null;
        Mail::assertSent(ResetPinMail::class, function (ResetPinMail $mail) use (&$code) {
            $code = $mail->code;
            return true;
        });

        $this->travel(11)->minutes();
        $this->postJson('/api/auth/pin/reset', ['code' => $code, 'pin' => '1357'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.code.0', 'Code expiré. Demandez-en un nouveau.');
        $this->assertNull($this->organizer->fresh()->pin_hash);
    }

    // ── Empreinte : jeton d'appareil ──────────────────────────

    public function test_jeton_d_appareil_connexion_confirmation_et_revocation(): void
    {
        $this->postJson('/api/auth/devices', ['password' => 'mauvais', 'device_name' => 'Pixel 8'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('errors.password.0', 'Mot de passe incorrect.');

        $this->withPin();
        $response = $this->postJson('/api/auth/devices', ['password' => 'password', 'device_name' => 'Pixel 8'], $this->as($this->organizer))
            ->assertCreated()->assertJsonStructure(['device_token', 'device_id']);
        $token = $response->json('device_token');
        $this->assertGreaterThanOrEqual(64, strlen($token));
        $this->assertSame(hash('sha256', $token), UserDevice::find($response->json('device_id'))->token_hash); // jamais en clair

        // Connexion par empreinte : même réponse que /auth/login
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/biometric', ['device_token' => $token])->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in', 'user' => ['id', 'email', 'role', 'has_pin']])
            ->assertJsonPath('user.id', $this->organizer->id)
            ->assertJsonPath('user.has_pin', true);

        // Confirmation par le jeton, uniquement pour son propriétaire
        $this->confirm(['X-Device-Token' => $token])->assertNotFound();
        $other = $this->user('autre@test.com', 'organizer');
        $this->deleteJson(self::PROTECTED, [], $this->as($other, ['X-Device-Token' => $token]))
            ->assertStatus(403)->assertJsonPath('code', 'device_invalid');
        $this->confirm(['X-Device-Token' => 'inconnu'])->assertStatus(403)->assertJsonPath('code', 'device_invalid');

        // Révocation de ce téléphone
        $this->deleteJson('/api/auth/devices/current', [], $this->as($this->organizer, ['X-Device-Token' => $token]))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/biometric', ['device_token' => $token])->assertStatus(401)->assertJsonPath('code', 'device_invalid');
        $this->confirm(['X-Device-Token' => $token])->assertStatus(403)->assertJsonPath('code', 'device_invalid');
        $this->deleteJson('/api/auth/devices/current', [], $this->as($this->organizer, ['X-Device-Token' => $token]))->assertStatus(403);
    }

    public function test_reinitialisation_du_mot_de_passe_revoque_les_jetons(): void
    {
        $first = $this->device($this->organizer);
        $second = $this->device($this->organizer);
        $other = $this->device($this->user('autre@test.com', 'organizer'));

        $this->organizer->forceFill(['password_reset_code' => '123456', 'password_reset_expires_at' => now()->addMinutes(10)])->save();
        $this->postJson('/api/auth/reset-password', [
            'email' => 'orga@test.com', 'code' => '123456', 'password' => 'nouveau-mdp', 'password_confirmation' => 'nouveau-mdp',
        ])->assertOk();

        foreach ([$first, $second] as $token) {
            $this->postJson('/api/auth/biometric', ['device_token' => $token])->assertStatus(401);
        }
        $this->postJson('/api/auth/biometric', ['device_token' => $other])->assertOk(); // autre compte : intact
    }
}
