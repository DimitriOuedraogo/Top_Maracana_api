<?php

namespace Tests\Feature;

use App\Filament\Resources\Reports\Pages\ListReports;
use App\Filament\Widgets\AlertsBanner;
use App\Models\AdminAction;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\Report;
use App\Models\Team;
use App\Models\User;
use App\Services\Admin\OrganizerStats;
use App\Services\Admin\Timeline;
use App\Services\FcmService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** Signalements : envoyés depuis l'app, traités ou rejetés dans le tableau de bord */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $organizer;
    private User $player;
    private Competition $competition;
    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer']);
        $this->player = User::forceCreate(['name' => 'Capitaine Awa', 'phone' => '+22670000002', 'role' => 'team_manager']);
        $this->competition = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Faso Coupe', 'location' => 'Ouaga',
            'start_date' => '2026-12-01', 'max_teams' => 8, 'players_per_team' => 5, 'status' => 'registration_open', 'registration_fee' => 10000]);
        $this->team = Team::create(['manager_id' => $this->organizer->id, 'name' => 'Les Aigles']);
    }

    private function as(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    public function test_signaler_un_maracana_ou_une_equipe_depuis_l_app(): void
    {
        $this->postJson("/api/v1/competitions/{$this->competition->id}/reports", ['reason' => 'fraud', 'message' => 'Plus de réponse après le paiement.'])
            ->assertUnauthorized();

        $this->postJson("/api/v1/competitions/{$this->competition->id}/reports", ['reason' => 'fraud', 'message' => 'Plus de réponse après le paiement.'], $this->as($this->player))
            ->assertCreated()->assertExactJson(['success' => true, 'message' => 'Merci, ton signalement a été transmis à l\'équipe Top Maracana.']);

        // Un seul signalement ouvert par personne et par élément
        $this->postJson("/api/v1/competitions/{$this->competition->id}/reports", ['reason' => 'fake'], $this->as($this->player))
            ->assertStatus(409)->assertJsonPath('code', 'already_reported');
        // Pas son propre Maracana ; motif obligatoire et connu
        $this->postJson("/api/v1/competitions/{$this->competition->id}/reports", ['reason' => 'fake'], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('code', 'cannot_report_own');
        $this->postJson("/api/v1/teams/{$this->team->id}/reports", ['reason' => 'nope'], $this->as($this->player))
            ->assertStatus(422)->assertJsonPath('errors.reason.0', 'Motif invalide.');

        $this->postJson("/api/v1/teams/{$this->team->id}/reports", ['reason' => 'behaviour'], $this->as($this->player))->assertCreated();
        $this->assertSame(['Maracana · Faso Coupe', 'Équipe · Les Aigles'], Report::orderBy('id')->get()->map->targetLabel()->all());
    }

    public function test_traiter_un_signalement_dans_le_tableau_de_bord(): void
    {
        $this->postJson("/api/v1/competitions/{$this->competition->id}/reports", ['reason' => 'fraud'], $this->as($this->player))->assertCreated();
        $report = Report::sole();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin, 'web');

        Livewire::test(AlertsBanner::class)->assertSee('1 signalement(s) à traiter.');
        $this->assertSame('1', \App\Filament\Resources\Reports\ReportResource::getNavigationBadge());
        $this->assertSame(1, app(OrganizerStats::class)->summary($this->organizer)['reports']);
        $this->assertTrue(app(Timeline::class)->competition($this->competition)->pluck('text')->contains('Signalement (Arnaque / argent non rendu) par Capitaine Awa'));

        $this->get('/admin/signalements')->assertOk();
        Livewire::test(ListReports::class)
            ->assertCanSeeTableRecords([$report])->assertSee('Maracana · Faso Coupe')->assertSee('À TRAITER')
            ->callTableAction('resolved', $report, data: ['resolution' => 'Maracana masqué, organisateur averti'])
            ->assertNotified('Signalement traité.');

        $report->refresh();
        $this->assertSame([Report::RESOLVED, $this->admin->id, 'Maracana masqué, organisateur averti'], [$report->status, $report->handled_by, $report->resolution]);
        $this->assertSame('report_resolved', AdminAction::sole()->action);
        $this->assertSame(1, AppNotification::where('user_id', $this->player->id)->where('type', 'report_handled')->count());

        Livewire::test(ListReports::class)->assertCanNotSeeTableRecords([$report]); // onglet « À traiter »
        $this->assertNull(\App\Filament\Resources\Reports\ReportResource::getNavigationBadge());
    }
}
