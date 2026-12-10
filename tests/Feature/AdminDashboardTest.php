<?php

namespace Tests\Feature;

use App\Filament\Resources\AdminActions\Pages\ListAdminActions;
use App\Filament\Resources\Competitions\Pages\ListCompetitions;
use App\Filament\Resources\Competitions\Pages\ViewCompetition;
use App\Filament\Resources\SmsLogs\Pages\ListSmsLogs;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Widgets\ActivityStatsOverview;
use App\Filament\Widgets\DailyActivityChart;
use App\Filament\Widgets\SmsStatsOverview;
use App\Models\AdminAction;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\SmsLog;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\FcmService;
use App\Services\SecurityService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Concerns\FakesSms;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * Tableau de bord admin : accès, double authentification, actions de support et de modération,
 * et leurs effets sur l'API de l'app.
 */
class AdminDashboardTest extends TestCase
{
    use RefreshDatabase, FakesSms;

    private User $admin;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeSms();
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));

        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('mot-de-passe-solide'), 'role' => 'admin']);
        $this->admin->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP'); // Google Authenticator déjà configuré
        $this->member = User::forceCreate(['name' => 'Awa', 'phone' => '+22670123456', 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'organizer']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** Admin connecté au tableau de bord (à refaire après un appel à l'API, qui réinitialise les connexions) */
    private function asAdmin(): static
    {
        return $this->actingAsWeb($this->admin);
    }

    private function actingAsWeb(User $user): static
    {
        $this->flushSession();

        return $this->actingAs($user, 'web');
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    private function competition(array $attributes = []): Competition
    {
        return Competition::create($attributes + ['organizer_id' => $this->member->id, 'name' => 'Maracana de Ouaga', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open', 'registration_fee' => 5000]);
    }

    // ── Accès ─────────────────────────────────────────────────

    public function test_acces_reserve_aux_admins(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');

        // Un compte de l'app (même organisateur) n'a pas accès
        $this->member->forceFill(['email' => 'awa@test.com', 'password' => Hash::make('mot-de-passe-solide')])->save();
        $this->actingAsWeb($this->member)->get('/admin')->assertForbidden();

        // Pour l'instant (ADMIN_MFA=false) : e-mail + mot de passe suffisent, pas de Google Authenticator
        $this->assertFalse(config('admin.mfa'));
        $newAdmin = User::forceCreate(['name' => 'Nouveau', 'email' => 'nouveau@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->actingAsWeb($newAdmin)->get('/admin/users')->assertOk();

        $this->asAdmin()->get('/admin')->assertOk();
        $this->get('/admin/users')->assertOk();

        // Admin bloqué : plus d'accès
        $this->admin->forceFill(['blocked_at' => now()])->save();
        $this->actingAsWeb($this->admin->fresh())->get('/admin')->assertForbidden();
    }

    public function test_commande_de_creation_d_un_admin(): void
    {
        $this->artisan('admin:create', ['email' => 'support@top-maracana.test', '--name' => 'Support'])
            ->expectsQuestion('Mot de passe (6 caractères minimum)', 'abc12')
            ->expectsQuestion('Confirmez le mot de passe', 'abc12')
            ->expectsOutput('Le mot de passe doit contenir au moins 6 caractères.')
            ->assertFailed();

        $this->artisan('admin:create', ['email' => 'Support@Top-Maracana.test', '--name' => 'Support'])
            ->expectsQuestion('Mot de passe (6 caractères minimum)', 'abc123')
            ->expectsQuestion('Confirmez le mot de passe', 'abc123')
            ->assertSuccessful();

        $support = User::where('email', 'support@top-maracana.test')->sole();
        $this->assertSame('admin', $support->role);
        $this->assertTrue(Hash::check('abc123', $support->password));
        $this->assertTrue($support->canAccessPanel(Filament::getPanel('admin')));
    }

    // ── Pages ─────────────────────────────────────────────────

    public function test_les_pages_et_indicateurs_s_affichent(): void
    {
        $competition = $this->competition();
        SmsLog::create(['type' => 'code', 'recipient' => '+22670123456', 'text' => 'Maracana : votre code est ••••••.', 'status' => SmsLog::FAILED, 'cost' => 10, 'currency' => 'XOF', 'provider_status' => 'DELIVERY_SMSC_REJECT']);
        $this->asAdmin();

        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$this->member])->searchTable('70123456')->assertCanSeeTableRecords([$this->member]);
        Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])->assertOk()->assertSee('+226 70 12 34 56');
        Livewire::test(ListCompetitions::class)->assertCanSeeTableRecords([$competition])->assertSee('5 000 FCFA');
        Livewire::test(ViewCompetition::class, ['record' => $competition->getRouteKey()])->assertOk();
        Livewire::test(ListSmsLogs::class)->assertCanSeeTableRecords(SmsLog::all())->assertSee('DELIVERY_SMSC_REJECT');
        Livewire::test(ListAdminActions::class)->assertOk();

        Livewire::test(ActivityStatsOverview::class)->assertSee('Utilisateurs')->assertSee('Tournois en cours');
        Livewire::test(SmsStatsOverview::class)->assertSee('Crédit AQILAS')->assertSee('Indisponible'); // pas de token en test
        Livewire::test(DailyActivityChart::class)->assertOk();
    }

    // ── Support des utilisateurs ──────────────────────────────

    public function test_blocage_refuse_l_api_puis_deblocage(): void
    {
        $deviceToken = app(SecurityService::class)->enableBiometric($this->member, null, 'Pixel')['device_token'];
        $token = $this->bearer($this->member);
        $this->getJson('/api/v1/auth/me', $token)->assertOk();

        $this->asAdmin();
        Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])
            ->callAction('suspend', data: ['reason' => 'Faux tournois à répétition', 'duration' => 'permanent'])
            ->assertNotified('Compte suspendu.');

        $this->assertTrue($this->member->fresh()->isBlocked());
        $blocked = ['success' => false, 'code' => 'account_blocked', 'message' => 'Ce compte a été suspendu. Contactez le support Top Maracana.'];

        // Session déjà ouverte : refusée
        $this->getJson('/api/v1/auth/me', $this->bearer($this->member))->assertForbidden()->assertExactJson($blocked);
        // Connexion : refusée, aucun SMS
        $this->postJson('/api/v1/auth/login', ['phone' => '70123456', 'pin' => '2580', 'device_name' => 'Pixel'])->assertForbidden()->assertExactJson($blocked);
        // Empreinte : refusée
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $deviceToken])->assertForbidden()->assertExactJson($blocked);
        // Code oublié : même réponse qu'un numéro inconnu, aucun SMS
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '70123456'])->assertOk();
        $this->assertSmsCount(0);

        $action = AdminAction::where('action', 'user_blocked')->sole();
        $this->assertSame([$this->admin->id, $this->member->id, 'Awa', ['reason' => 'Faux tournois à répétition', 'type' => 'permanent']], [$action->admin_id, $action->subject_id, $action->subject_label, $action->details]);

        $this->asAdmin();
        Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()])->callAction('unblock')->assertNotified('Suspension levée.');
        $this->getJson('/api/v1/auth/me', $this->bearer($this->member))->assertOk();
        $this->assertSame(['user_blocked', 'user_unblocked'], AdminAction::orderBy('id')->pluck('action')->all());
    }

    public function test_un_admin_ne_peut_pas_se_bloquer_lui_meme(): void
    {
        $this->asAdmin();
        Livewire::test(ViewUser::class, ['record' => $this->admin->getRouteKey()])->assertActionHidden('suspend');
    }

    public function test_code_secret_telephones_numero_et_compteur_sms(): void
    {
        $this->member->forceFill(['pin_failed_attempts' => 5, 'pin_locked_until' => now()->addMinutes(10)])->save();
        $deviceToken = app(SecurityService::class)->enableBiometric($this->member, null, 'Pixel')['device_token'];
        User::forceCreate(['name' => 'Autre', 'phone' => '+22660000000', 'role' => 'team_manager']);
        $this->asAdmin();
        $page = fn () => $this->asAdmin() && true ? Livewire::test(ViewUser::class, ['record' => $this->member->getRouteKey()]) : null;

        $page()->callAction('unlockPin')->assertNotified('Code secret débloqué.');
        $this->assertSame([0, null], [$this->member->fresh()->pin_failed_attempts, $this->member->fresh()->pin_locked_until]);

        $page()->callAction('revokeDevices')->assertNotified('Téléphones révoqués.');
        $this->postJson('/api/v1/auth/biometric', ['device_token' => $deviceToken])->assertStatus(401)->assertJsonPath('code', 'device_invalid');

        // Numéro invalide ou déjà pris : refusé, rien ne change
        $page()->callAction('changePhone', data: ['phone' => '80 12 34 56'])->assertNotified('Numéro de téléphone invalide. Exemple : 70 12 34 56.');
        $page()->callAction('changePhone', data: ['phone' => '60 00 00 00'])->assertNotified('Ce numéro est déjà utilisé par un autre compte.');
        $this->assertSame('+22670123456', $this->member->fresh()->phone);

        $page()->callAction('changePhone', data: ['phone' => '76 11 22 33'])->assertNotified('Numéro corrigé.');
        $this->assertSame('+22676112233', $this->member->fresh()->phone);

        // Compteur SMS : 3 demandes dans les 24 h → bloqué, puis remis à zéro
        foreach (range(1, 3) as $i) {
            SmsMessage::forceCreate(['phone' => '+22676112233', 'purpose' => 'reset', 'status' => SmsMessage::SENT, 'created_at' => now()->subHours(4 + $i)]);
        }
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '76112233'])->assertStatus(429)->assertJsonPath('code', 'sms_limit_reached');

        $page()->callAction('resetSmsCounter')->assertNotified('Compteur SMS remis à zéro.');
        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '76112233'])->assertOk();
        $this->assertSmsCount(1);

        $this->assertSame(
            ['user_pin_unlocked', 'user_devices_revoked', 'user_phone_changed', 'user_sms_counter_reset'],
            AdminAction::orderBy('id')->pluck('action')->all()
        );
        $this->assertSame(['from' => '+22670123456', 'to' => '+22676112233'], AdminAction::where('action', 'user_phone_changed')->value('details'));
        $this->assertSame(3, AdminAction::where('action', 'user_sms_counter_reset')->value('details')['requests_removed']);
    }

    // ── Modération des compétitions ───────────────────────────

    public function test_verifier_masquer_et_reafficher_une_competition(): void
    {
        $competition = $this->competition();
        $other = User::forceCreate(['name' => 'Autre', 'phone' => '+22660000000', 'role' => 'team_manager']);
        $this->asAdmin();
        $page = fn () => $this->asAdmin() && true ? Livewire::test(ViewCompetition::class, ['record' => $competition->getRouteKey()]) : null;

        $page()->callAction('verify')->assertNotified('Compétition vérifiée.');
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()->assertJsonPath('competition.is_verified', true);

        $page()->callAction('hide', data: ['reason' => 'Frais d\'inscription suspects'])->assertNotified('Compétition masquée.');

        // Absente de la liste publique, détail réservé à l'organisateur
        $this->assertNotContains($competition->id, collect($this->getJson('/api/v1/competitions')->json('competitions.data'))->pluck('id'));
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertNotFound();
        $this->getJson("/api/v1/competitions/{$competition->id}", $this->bearer($other))->assertNotFound();
        $this->getJson("/api/v1/competitions/{$competition->id}", $this->bearer($this->member))->assertOk()
            ->assertJsonPath('competition.hidden_at', fn ($date) => $date !== null)
            ->assertJsonMissingPath('competition.hidden_reason');

        // Organisateur prévenu avec le motif
        $this->assertSame(
            "Ton tournoi Maracana de Ouaga a été masqué par l'équipe Top Maracana. Motif : Frais d'inscription suspects",
            AppNotification::where('user_id', $this->member->id)->where('type', 'competition_moderated')->sole()->body
        );

        $page()->callAction('unhide')->assertNotified('Compétition de nouveau visible.');
        $this->assertContains($competition->id, collect($this->getJson('/api/v1/competitions')->json('competitions.data'))->pluck('id'));

        $this->assertSame(['competition_verified', 'competition_hidden', 'competition_unhidden'], AdminAction::orderBy('id')->pluck('action')->all());
    }
}
