<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use App\Services\Admin\DashboardHome;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Accueil du tableau de bord (design system v2) : salutation, tuiles, chiffres, Maracanas à valider
 * triés par urgence ; courbes et activité sur la page « Activité » (principal).
 */
class AdminHomeTest extends TestCase
{
    use RefreshDatabase;

    private User $principal;
    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-19 09:00:00');
        config(['admin.principal_email' => 'chef@top-maracana.test', 'competitions.review_required' => true]);

        $this->principal = User::forceCreate(['name' => 'Dimitri Ouedraogo', 'email' => 'chef@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pending(string $name, string $submittedAt, int $rejections = 0): Competition
    {
        $competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => $name, 'location' => 'Ouaga',
            'start_date' => '2027-01-10', 'max_teams' => 8, 'players_per_team' => 5, 'status' => Competition::PENDING_REVIEW]);
        $competition->forceFill(['submitted_at' => $submittedAt, 'submissions_count' => $rejections + 1, 'rejections_count' => $rejections])->save();

        return $competition;
    }

    public function test_salutation_selon_l_heure(): void
    {
        $this->assertSame('Bonsoir', DashboardHome::greeting(Carbon::parse('2026-12-19 04:59')));
        $this->assertSame('Bonjour', DashboardHome::greeting(Carbon::parse('2026-12-19 05:00')));
        $this->assertSame('Bonjour', DashboardHome::greeting(Carbon::parse('2026-12-19 17:59')));
        $this->assertSame('Bonsoir', DashboardHome::greeting(Carbon::parse('2026-12-19 18:00')));
    }

    public function test_accueil_avec_maracanas_a_valider_les_plus_urgents_d_abord(): void
    {
        $this->pending('Coupe récente', '2026-12-19 08:00:00');
        $this->pending('Coupe en retard', '2026-12-18 07:00:00', rejections: 1);
        $this->pending('Coupe d hier', '2026-12-18 20:00:00');

        $this->actingAs($this->principal, 'web')->get('/admin')->assertOk()
            ->assertSee('Bonjour')->assertSee('Dimitri Ouedraogo')->assertSee('Administrateur principal')
            ->assertSee('Maracanas à valider')->assertSee('Matchs du jour')
            ->assertSee('Inscriptions ouvertes')->assertSee('Signalements')
            ->assertSeeInOrder(['À valider', 'Coupe en retard', 'EN RETARD', 'Coupe d hier', '19/12 à 20:00', 'Coupe récente', '20/12 à 08:00'])
            ->assertSee('renvoi')
            ->assertDontSee('Maracana(s) à valider.'); // pas en double dans les alertes
    }

    public function test_accueil_sans_rien_a_valider(): void
    {
        $this->actingAs($this->principal, 'web')->get('/admin')->assertOk()
            ->assertSee('Aucun Maracana à valider : tout est à jour.');
    }

    public function test_page_activite_reservee_au_principal(): void
    {
        $this->actingAs($this->principal, 'web')->get('/admin/systeme/activite')->assertOk()->assertSee('ActivityStatsOverview')->assertSee('DailyActivityChart'); // widgets chargés en différé
    }

    public function test_l_admin_maracanas_n_a_pas_la_page_activite(): void
    {
        $maracanas = User::forceCreate(['name' => 'Awa', 'email' => 'awa@top-maracana.test', 'password' => Hash::make('abc123'),
            'role' => 'admin', 'admin_role' => User::ADMIN_COMPETITIONS]);
        $this->actingAs($maracanas, 'web')->get('/admin/systeme/activite')->assertForbidden();
        $this->get('/admin')->assertOk()->assertSee('Administrateur Maracanas')->assertDontSee('/admin/systeme/activite');
    }
    // ── Menu simplifié ────────────────────────────────────────

    /** Libellés du menu : [groupe => [entrées]] */
    private function menu(User $admin): array
    {
        $this->actingAs($admin, 'web')->get('/admin')->assertOk();

        return collect(Filament::getNavigation())
            ->mapWithKeys(fn ($group) => [(string) $group->getLabel() => collect($group->getItems())->map(fn ($item) => $item->getLabel())->values()->all()])
            ->all();
    }

    public function test_menu_de_l_admin_maracanas(): void
    {
        $maracanas = User::forceCreate(['name' => 'Awa', 'email' => 'awa@top-maracana.test', 'password' => Hash::make('abc123'),
            'role' => 'admin', 'admin_role' => User::ADMIN_COMPETITIONS]);

        $this->assertSame(['' => ['Accueil', 'Maracanas', 'Matchs', 'Signalements', 'Organisateurs']], $this->menu($maracanas));
    }

    public function test_menu_de_l_admin_principal(): void
    {
        $this->assertSame([
            ''               => ['Accueil', 'Maracanas', 'Matchs', 'Signalements', 'Organisateurs'],
            'Administration' => ['Tous les comptes', 'Administrateurs', 'Système', 'Journal des actions'],
        ], $this->menu($this->principal));

        // Système : santé, SMS et activité en onglets ; l entrée du menu ouvre la santé
        $this->get('/admin/systeme')->assertRedirect('/admin/systeme/sante');
        $this->get('/admin/systeme/sante')->assertOk()->assertSeeInOrder(['Santé', 'SMS', 'Activité']);
        $this->get('/admin/admin-actions')->assertOk()->assertSee('Journal des actions')->assertDontSee('Action Admins');
    }

    public function test_pages_retirees_du_menu_toujours_accessibles(): void
    {
        $this->actingAs($this->principal, 'web');
        foreach (['/admin/matchs-du-jour', '/admin/registrations', '/admin/corrections', '/admin/equipes'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/admin')->assertSee('/admin/matchs?tab=today', false); // tuile « Matchs du jour »
    }
}
