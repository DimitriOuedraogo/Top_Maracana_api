<?php

namespace Tests\Feature;

use App\Mail\SimpleMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * E-mail facultatif de l'organisateur : code envoyé à l'adresse, vérification, changement, retrait,
 * limites, adresse d'un autre compte refusée, bandeau « Ajoute ton e-mail ».
 */
class AccountEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');
        Mail::fake();
        config(['admin.principal_email' => 'chef@top-maracana.test']);
        $this->organizer = User::forceCreate(['name' => 'Moussa Traoré', 'phone' => '+22670000001', 'role' => 'organizer']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(?User $user = null): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user ?? $this->organizer)];
    }

    /** Code envoyé dans le dernier e-mail */
    private function lastCode(): string
    {
        $code = null;
        Mail::assertQueued(SimpleMail::class, function (SimpleMail $mail) use (&$code) {
            $code = $mail->letter['code'] ?? $code;

            return true;
        });

        return $code;
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    public function test_bandeau_puis_ajout_et_verification(): void
    {
        $this->getJson('/api/v1/auth/me', $this->as())->assertOk()
            ->assertJsonPath('user.email_prompt', true)->assertJsonPath('user.email_verified', false);

        $this->postJson('/api/v1/auth/email', ['email' => '  Moussa@Gmail.com '], $this->as())->assertOk()
            ->assertJsonPath('pending_email', 'moussa@gmail.com')->assertJsonPath('expires_in', 900)->assertJsonPath('resend_after', 60);

        Mail::assertQueued(SimpleMail::class, fn (SimpleMail $mail) => $mail->hasTo('moussa@gmail.com')
            && str_starts_with($mail->letter['subject'], 'Ton code Top Maracana : ') && $mail->letter['name'] === 'Moussa');
        $this->assertNull($this->organizer->fresh()->email); // pas encore enregistrée

        $this->postJson('/api/v1/auth/email/verify', ['code' => $this->lastCode()], $this->as())->assertOk()
            ->assertJsonPath('user.email', 'moussa@gmail.com')->assertJsonPath('user.email_verified', true)
            ->assertJsonPath('user.email_prompt', false)->assertJsonPath('user.pending_email', null);
        $this->assertSame('moussa@gmail.com', $this->organizer->fresh()->verifiedEmail());
    }

    public function test_code_faux_expire_et_invalide(): void
    {
        $this->postJson('/api/v1/auth/email', ['email' => 'moussa@gmail.com'], $this->as())->assertOk();
        $wrong = $this->lastCode() === '000000' ? '111111' : '000000';

        for ($i = 4; $i >= 1; $i--) {
            $this->postJson('/api/v1/auth/email/verify', ['code' => $wrong], $this->as())->assertStatus(400)
                ->assertJsonPath('code', 'invalid_code')->assertJsonPath('attempts_left', $i);
        }
        $this->postJson('/api/v1/auth/email/verify', ['code' => $wrong], $this->as())->assertStatus(400)->assertJsonPath('code', 'code_invalidated');
        $this->postJson('/api/v1/auth/email/verify', ['code' => $wrong], $this->as())->assertStatus(400)->assertJsonPath('code', 'no_pending_email');

        // Nouveau code, puis expiré après 15 minutes
        $this->later(61);
        $this->postJson('/api/v1/auth/email/resend', [], $this->as())->assertOk();
        $code = $this->lastCode();
        $this->later(15 * 60 + 1);
        $this->postJson('/api/v1/auth/email/verify', ['code' => $code], $this->as())->assertStatus(400)->assertJsonPath('code', 'code_expired');
    }

    public function test_limites_d_envoi(): void
    {
        $this->postJson('/api/v1/auth/email', ['email' => 'moussa@gmail.com'], $this->as())->assertOk();
        $this->postJson('/api/v1/auth/email/resend', [], $this->as())->assertStatus(429)->assertJsonPath('code', 'too_many_requests');

        for ($i = 2; $i <= 5; $i++) {
            $this->later(61);
            $this->postJson('/api/v1/auth/email/resend', [], $this->as())->assertOk();
        }
        $this->later(61);
        $this->postJson('/api/v1/auth/email/resend', [], $this->as())->assertStatus(429)->assertJsonPath('code', 'email_limit_reached');
        Mail::assertQueuedCount(5);
    }

    public function test_adresse_d_un_autre_compte_refusee(): void
    {
        User::forceCreate(['name' => 'Awa', 'email' => 'awa@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        User::forceCreate(['name' => 'Autre', 'phone' => '+22670000002', 'role' => 'organizer', 'email' => 'pris@gmail.com', 'email_verified_at' => now()]);

        foreach (['AWA@top-maracana.test', 'pris@gmail.com', 'chef@top-maracana.test'] as $email) {
            $this->postJson('/api/v1/auth/email', ['email' => $email], $this->as())->assertStatus(409)->assertJsonPath('code', 'email_taken');
        }
        $this->postJson('/api/v1/auth/email', ['email' => 'pas-un-email'], $this->as())->assertStatus(422)->assertJsonValidationErrors('email');
        Mail::assertNothingQueued();

        // Un admin ne change pas son e-mail depuis l'app
        $admin = User::where('role', 'admin')->first();
        $this->postJson('/api/v1/auth/email', ['email' => 'nouveau@gmail.com'], $this->as($admin))->assertForbidden()->assertJsonPath('code', 'forbidden');
    }

    public function test_changement_previent_l_ancienne_adresse_puis_retrait(): void
    {
        $this->organizer->forceFill(['email' => 'ancien@gmail.com', 'email_verified_at' => now()])->save();

        $this->postJson('/api/v1/auth/email', ['email' => 'ancien@gmail.com'], $this->as())->assertStatus(409)->assertJsonPath('code', 'email_already_verified');
        $this->postJson('/api/v1/auth/email', ['email' => 'nouveau@gmail.com'], $this->as())->assertOk();
        $this->assertSame('ancien@gmail.com', $this->organizer->fresh()->verifiedEmail()); // reste active jusqu'à la vérification

        $this->postJson('/api/v1/auth/email/verify', ['code' => $this->lastCode()], $this->as())->assertOk()->assertJsonPath('user.email', 'nouveau@gmail.com');
        Mail::assertQueued(SimpleMail::class, fn (SimpleMail $mail) => $mail->hasTo('ancien@gmail.com') && $mail->letter['subject'] === 'Ton e-mail Top Maracana a été changé');

        $this->deleteJson('/api/v1/auth/email', [], $this->as())->assertOk()
            ->assertJsonPath('user.email', null)->assertJsonPath('user.email_verified', false)->assertJsonPath('user.email_prompt', true);
    }

    public function test_pas_de_bandeau_pour_un_joueur(): void
    {
        $captain = User::forceCreate(['name' => 'Capitaine', 'phone' => '+22670000003', 'role' => 'team_manager']);

        $this->getJson('/api/v1/auth/me', $this->as($captain))->assertOk()->assertJsonPath('user.email_prompt', false);
    }

    public function test_rendu_de_l_e_mail_de_code(): void
    {
        $this->postJson('/api/v1/auth/email', ['email' => 'moussa@gmail.com'], $this->as())->assertOk();
        Mail::assertQueued(SimpleMail::class, function (SimpleMail $mail) {
            $html = $mail->render();
            $this->assertStringContainsString('Salut Moussa,', $html);
            $this->assertStringContainsString('Vérifie ton e-mail', $html);
            $this->assertStringContainsString($mail->letter['code'], $html);
            $this->assertStringContainsString('max-width:560px', $html);
            $this->assertStringNotContainsString('<a href', $html); // pas de bouton

            return true;
        });
    }
}
