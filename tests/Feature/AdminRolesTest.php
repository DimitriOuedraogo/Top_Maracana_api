<?php

namespace Tests\Feature;

use App\Filament\Resources\Admins\Pages\ListAdmins;
use App\Filament\Resources\Organizers\Pages\ViewOrganizer;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\User;
use App\Services\Admin\AdminAccountService;
use App\Services\Admin\SystemHealth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Deux types d'admin : le principal (ADMIN_PRINCIPAL_EMAIL) gère tout, l'administrateur Maracanas
 * ne voit que ce qui concerne les Maracanas.
 */
class AdminRolesTest extends TestCase
{
    use RefreshDatabase;

    private User $principal;
    private User $maracanas;
    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['admin.principal_email' => 'Chef@Top-Maracana.test', 'admin.mfa' => false]);

        $this->principal = User::forceCreate(['name' => 'Chef', 'email' => 'chef@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->maracanas = User::forceCreate(['name' => 'Awa', 'email' => 'awa@top-maracana.test', 'password' => Hash::make('abc123'),
            'role' => 'admin', 'admin_role' => User::ADMIN_COMPETITIONS]);
        $this->organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'phone_verified_at' => now(), 'pin_hash' => Hash::make('2580'), 'role' => 'organizer']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function as(User $admin): self
    {
        return $this->actingAs($admin, 'web');
    }

    public function test_le_principal_est_reconnu_par_son_email(): void
    {
        $this->assertTrue($this->principal->isPrincipalAdmin());
        $this->assertFalse($this->maracanas->isPrincipalAdmin());
        $this->assertFalse($this->organizer->isPrincipalAdmin());
        $this->assertSame('Administrateur principal', $this->principal->adminRoleLabel());
        $this->assertSame('Administrateur Maracanas', $this->maracanas->adminRoleLabel());
    }

    public function test_sans_email_principal_configure_tous_les_admins_sont_principaux(): void
    {
        config(['admin.principal_email' => '']);

        $this->assertTrue($this->maracanas->isPrincipalAdmin());
        $this->as($this->maracanas)->get('/admin/users')->assertOk();
        $this->assertContains('Administrateur principal non désigné (ADMIN_PRINCIPAL_EMAIL dans le .env) : tous les admins ont accès à tout.',
            array_column(app(SystemHealth::class)->alerts(), 'message'));
    }

    public function test_l_admin_maracanas_n_accede_pas_aux_pages_du_principal(): void
    {
        $this->as($this->maracanas);

        foreach (['/admin/users', '/admin/administrateurs', '/admin/systeme', '/admin/systeme/sante', '/admin/systeme/activite', '/admin/systeme/sms', '/admin/admin-actions'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->get("/admin/users/{$this->organizer->id}")->assertForbidden();
    }

    public function test_l_admin_maracanas_voit_les_maracanas(): void
    {
        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Faso Coupe', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open']);

        $this->as($this->maracanas);
        $this->get('/admin')->assertOk()->assertDontSee('SMS');
        foreach (['/admin/competitions', "/admin/competitions/{$competition->id}", '/admin/organisateurs',
            "/admin/organisateurs/{$this->organizer->id}", '/admin/equipes', '/admin/signalements'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_l_admin_maracanas_n_a_pas_les_actions_de_compte_sur_l_organisateur(): void
    {
        $this->as($this->maracanas);
        Livewire::test(ViewOrganizer::class, ['record' => $this->organizer->id])->assertActionDoesNotExist('suspend');

        $this->as($this->principal);
        Livewire::test(ViewOrganizer::class, ['record' => $this->organizer->id])->assertActionExists('suspend');
    }

    public function test_alertes_systeme_reservees_au_principal(): void
    {
        $health = app(SystemHealth::class);
        $system = $health->alerts(system: true);
        $maracanas = $health->alerts(system: false);

        $this->assertNotEmpty($system); // file d'attente / planificateur jamais vus en test
        $this->assertEmpty($maracanas);
    }

    public function test_le_principal_gere_les_admins(): void
    {
        $accounts = app(AdminAccountService::class);

        $admin = $accounts->create($this->principal, 'Issa', ' Issa@Top-Maracana.test ', 'abc123', User::ADMIN_COMPETITIONS);
        $this->assertSame('issa@top-maracana.test', $admin->email);
        $this->assertSame(User::ADMIN_COMPETITIONS, $admin->admin_role);
        $this->assertTrue($admin->isAdmin());

        $accounts->disable($this->principal, $admin);
        $this->assertTrue($admin->fresh()->isBlocked());
        $this->assertFalse($admin->fresh()->canAccessPanel(Filament::getPanel('admin')));

        $accounts->enable($this->principal, $admin);
        $this->assertFalse($admin->fresh()->isBlocked());

        $accounts->resetPassword($this->principal, $admin, 'nouveau1');
        $this->assertTrue(Hash::check('nouveau1', $admin->fresh()->password));

        $accounts->delete($this->principal, $admin);
        $this->assertNull(User::find($admin->id));

        $this->assertSame(['admin_created', 'admin_disabled', 'admin_enabled', 'admin_password_reset', 'admin_deleted'],
            AdminAction::orderBy('created_at')->orderBy('id')->pluck('action')->all());
        $this->assertTrue(AdminAction::pluck('admin_id')->every(fn ($id) => $id === $this->principal->id));
    }

    public function test_le_principal_ajoute_un_admin_depuis_la_page(): void
    {
        $this->as($this->principal)->get('/admin/administrateurs')->assertOk()->assertSee('Awa');

        Livewire::test(ListAdmins::class)
            ->callAction('create', ['name' => 'Issa', 'email' => 'issa@top-maracana.test', 'password' => 'abc123', 'admin_role' => User::ADMIN_COMPETITIONS])
            ->assertHasNoActionErrors();

        $this->assertSame(User::ADMIN_COMPETITIONS, User::where('email', 'issa@top-maracana.test')->value('admin_role'));
    }

    public function test_regles_de_gestion_des_admins(): void
    {
        $accounts = app(AdminAccountService::class);

        $this->assertRejected(fn () => $accounts->create($this->maracanas, 'Issa', 'issa@top-maracana.test', 'abc123'), 'Seul l\'administrateur principal');
        $this->assertRejected(fn () => $accounts->disable($this->maracanas, $this->principal), 'Seul l\'administrateur principal');
        $this->assertRejected(fn () => $accounts->disable($this->principal, $this->principal), 'ne peut pas être modifié');
        $this->assertRejected(fn () => $accounts->delete($this->principal, $this->organizer), 'n\'est pas un compte admin');
        $this->assertRejected(fn () => $accounts->create($this->principal, 'X', 'AWA@top-maracana.test', 'abc123'), 'déjà cette adresse');
        $this->assertRejected(fn () => $accounts->create($this->principal, 'X', 'chef@top-maracana.test', 'abc123'), 'administrateur principal');
        $this->assertRejected(fn () => $accounts->create($this->principal, 'X', 'x@top-maracana.test', 'abc123', 'super'), 'Rôle inconnu');

        $this->assertSame(0, AdminAction::count());
    }

    public function test_commande_admin_create_donne_le_role_maracanas(): void
    {
        config(['admin.password_min_length' => 6]);
        $this->artisan('admin:create', ['email' => 'nouveau@top-maracana.test', '--name' => 'Nouveau'])
            ->expectsQuestion('Mot de passe (6 caractères minimum)', 'abc123')
            ->expectsQuestion('Confirme le mot de passe', 'abc123')
            ->assertSuccessful();

        $this->assertSame(User::ADMIN_COMPETITIONS, User::where('email', 'nouveau@top-maracana.test')->value('admin_role'));
    }

    private function assertRejected(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail("Refus attendu : $message");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, collect($e->errors())->flatten()->first());
        }
    }
}
