<?php

namespace Tests\Feature;

use App\Filament\Resources\Competitions\Pages\ViewCompetition;
use App\Mail\CompetitionSubmittedMail;
use App\Mail\SimpleMail;
use App\Models\AdminAction;
use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\CompetitionReview;
use App\Models\User;
use App\Services\Admin\CompetitionReviewService;
use App\Services\FcmService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Validation des Maracanas : formulaire par étapes (brouillon), envoi, retrait, décision de l'admin,
 * limite de renvois, expiration des brouillons, interrupteur COMPETITION_REVIEW_REQUIRED.
 */
class CompetitionReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-10-17 10:00:00');
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send'));
        config(['competitions.review_required' => true, 'security.confirm_actions' => true]);

        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin']);
        $this->organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer', 'pin_hash' => Hash::make('2580')]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $datetime): void
    {
        Carbon::setTestNow($datetime);
        CarbonImmutable::setTestNow($datetime);
    }

    /** Requête suivante sans compte connecté */
    private function guest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
    }

    private function as(?User $user = null, array $headers = []): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user ?? $this->organizer)] + $headers;
    }

    private function step1(array $overrides = []): array
    {
        return array_merge(['name' => 'Maracana de Ouaga', 'location' => 'Stade municipal', 'start_date' => '2026-11-01',
            'max_teams' => 8, 'players_per_team' => 5, 'registration_fee' => 5000], $overrides);
    }

    private function step2(): array
    {
        return ['days' => [6, 0], 'matches_per_day' => 2, 'has_third_place' => true,
            'time_slots' => [['start_time' => '16:00', 'end_time' => '17:30'], ['start_time' => '18:00', 'end_time' => '19:30']]];
    }

    private function step3(): array
    {
        return ['prizes' => [['type' => 'rank', 'rank' => 1, 'amount' => 100000], ['type' => 'rank', 'rank' => 2, 'item' => 'Trophée']], 'prize_notes' => 'Offert par la mairie'];
    }

    /** Brouillon complet (3 étapes), renvoie son id */
    private function completeDraft(array $step1 = []): string
    {
        $id = $this->postJson('/api/v1/competitions', $this->step1($step1), $this->as())->assertCreated()->json('competition.id');
        $this->putJson("/api/v1/competitions/$id/steps/2", $this->step2(), $this->as())->assertOk();
        $this->putJson("/api/v1/competitions/$id/steps/3", $this->step3(), $this->as())->assertOk();

        return $id;
    }

    private function submitted(): Competition
    {
        $id = $this->completeDraft();
        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())->assertOk();

        return Competition::findOrFail($id);
    }

    private function adminPage(Competition $competition)
    {
        $this->flushSession();
        $this->actingAs($this->admin, 'web');

        return Livewire::test(ViewCompetition::class, ['record' => $competition->getRouteKey()]);
    }

    // ── Brouillon par étapes ──────────────────────────────────

    public function test_brouillon_cree_a_l_etape_1_puis_enregistre_etape_par_etape(): void
    {
        $created = $this->postJson('/api/v1/competitions', $this->step1(), $this->as(null, ['Idempotency-Key' => 'cle-1']))
            ->assertCreated()
            ->assertJsonPath('competition.status', 'draft')
            ->assertJsonPath('competition.completed_step', 1)
            ->assertJsonPath('competition.draft_expires_at', '2026-10-27T10:00:00+00:00')
            ->assertJsonPath('competition.review.resubmits_left', null)
            ->assertJsonPath('competition.review.max_resubmits', 5)
            ->assertJsonMissingPath('competition.creation_key');
        $id = $created->json('competition.id');

        // Requête rejouée (réponse perdue) : même brouillon, rien de créé
        $this->postJson('/api/v1/competitions', $this->step1(), $this->as(null, ['Idempotency-Key' => 'cle-1']))
            ->assertOk()->assertJsonPath('competition.id', $id);
        $this->assertSame(1, Competition::count());

        // On ne saute pas d'étape
        $this->putJson("/api/v1/competitions/$id/steps/3", $this->step3(), $this->as())
            ->assertStatus(422)->assertJsonPath('code', 'incomplete')->assertJsonPath('missing_steps', [2]);
        $this->putJson("/api/v1/competitions/$id/steps/4", [], $this->as())->assertNotFound();

        $this->putJson("/api/v1/competitions/$id/steps/2", ['days' => [], 'matches_per_day' => 3, 'time_slots' => [['start_time' => '16:00', 'end_time' => '17:00']]], $this->as())
            ->assertStatus(422)->assertJsonValidationErrors(['days', 'time_slots']);
        $this->putJson("/api/v1/competitions/$id/steps/2", $this->step2(), $this->as())
            ->assertOk()->assertJsonPath('competition.completed_step', 2)->assertJsonPath('competition.has_third_place', true);

        // 1er et 2e prix obligatoires
        $this->putJson("/api/v1/competitions/$id/steps/3", ['prizes' => [['type' => 'rank', 'rank' => 1, 'amount' => 1000]]], $this->as())
            ->assertStatus(422)->assertJsonPath('errors.prizes.0', 'Les récompenses du 1er et du 2e sont obligatoires.');
        $this->putJson("/api/v1/competitions/$id/steps/3", $this->step3(), $this->as())
            ->assertOk()->assertJsonPath('competition.completed_step', 3)->assertJsonCount(2, 'competition.prizes');

        // Étape 1 modifiée : remplacement complet (frais absents → 0), le reste est gardé
        $this->at('2026-10-20 08:00:00');
        $this->putJson("/api/v1/competitions/$id/steps/1", $this->step1(['registration_fee' => null, 'name' => 'Nouveau nom']), $this->as())
            ->assertOk()->assertJsonPath('competition.name', 'Nouveau nom')->assertJsonPath('competition.registration_fee', '0.00')
            ->assertJsonPath('competition.completed_step', 3)->assertJsonPath('competition.draft_expires_at', '2026-10-30T08:00:00+00:00');

        // Brouillon : invisible pour les autres, complet pour l'organisateur
        $other = User::forceCreate(['name' => 'Autre', 'phone' => '+22670000002', 'role' => 'team_manager']);
        $this->getJson("/api/v1/competitions/$id", $this->as($other))->assertNotFound();
        $this->guest();
        $this->getJson("/api/v1/competitions/$id")->assertNotFound();
        $this->getJson('/api/v1/competitions')->assertJsonCount(0, 'competitions.data');
        $this->getJson("/api/v1/competitions/$id", $this->as())->assertOk()->assertJsonPath('competition.completed_step', 3)
            ->assertJsonCount(2, 'competition.days')->assertJsonCount(2, 'competition.time_slots');
    }

    public function test_limite_de_brouillons_et_en_attente(): void
    {
        $this->submitted();
        foreach (range(1, 4) as $i) {
            $this->postJson('/api/v1/competitions', $this->step1(), $this->as())->assertCreated();
        }

        $this->postJson('/api/v1/competitions', $this->step1(), $this->as())
            ->assertStatus(409)->assertJsonPath('code', 'drafts_limit_reached')->assertJsonPath('limit', 5);
        $this->getJson('/api/v1/competitions/my', $this->as())->assertOk()
            ->assertJsonPath('meta', ['review_required' => true, 'drafts_count' => 5, 'drafts_limit' => 5, 'max_resubmits' => 5, 'min_days_before_start' => 3, 'review_hours' => 24])
            ->assertJsonCount(5, 'competitions');

        // Sans la validation (interrupteur éteint) : pas de limite
        config(['competitions.review_required' => false]);
        $this->postJson('/api/v1/competitions', $this->step1(), $this->as())->assertCreated();
    }

    // ── Envoi, attente, retrait ───────────────────────────────

    public function test_envoi_attente_et_retrait_de_la_demande(): void
    {
        $id = $this->postJson('/api/v1/competitions', $this->step1(['start_date' => '2026-10-19']), $this->as())->json('competition.id');

        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())
            ->assertStatus(422)->assertJsonPath('code', 'incomplete')->assertJsonPath('missing_steps', [2, 3]);
        $this->putJson("/api/v1/competitions/$id/steps/2", $this->step2(), $this->as())->assertOk();
        $this->putJson("/api/v1/competitions/$id/steps/3", $this->step3(), $this->as())->assertOk();

        // Au moins 3 jours avant le début
        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())
            ->assertStatus(422)->assertJsonPath('code', 'start_date_too_soon')->assertJsonPath('step', 1)->assertJsonPath('min_days', 3);
        $this->putJson("/api/v1/competitions/$id/steps/1", $this->step1(['start_date' => '2026-10-20']), $this->as())->assertOk();

        // Ancienne app : « Publier » demande la mise à jour
        $this->postJson("/api/v1/competitions/$id/publish", [], $this->as())->assertStatus(422)->assertJsonPath('code', 'app_update_required');

        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())->assertOk()
            ->assertJsonPath('message', 'Maracana envoyé pour validation. L\'équipe Top Maracana te répond sous 24 h, avant le 18/10 à 10:00.')
            ->assertJsonPath('competition.review.due_at', '2026-10-18T10:00:00+00:00')
            ->assertJsonPath('competition.status', 'pending_review')
            ->assertJsonPath('competition.review.submissions_count', 1)
            ->assertJsonPath('competition.review.submitted_at', '2026-10-17T10:00:00+00:00')
            ->assertJsonPath('competition.draft_expires_at', null);

        // En attente : ni modification, ni double envoi, invisible du public
        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())->assertStatus(409)->assertJsonPath('code', 'already_submitted');
        $this->putJson("/api/v1/competitions/$id/steps/1", $this->step1(), $this->as())->assertStatus(409)->assertJsonPath('code', 'competition_not_editable');
        $this->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'name' => 'X'], $this->as())->assertStatus(409)->assertJsonPath('code', 'competition_not_editable');
        $this->deleteJson("/api/v1/competitions/$id/poster", [], $this->as())->assertStatus(409);
        $this->guest();
        $this->getJson("/api/v1/competitions/$id")->assertNotFound();

        // Retrait : de nouveau un brouillon, sans consommer de renvoi
        $this->postJson("/api/v1/competitions/$id/withdraw", [], $this->as())->assertOk()
            ->assertJsonPath('competition.status', 'draft')->assertJsonPath('competition.review.resubmits_left', null);
        $this->postJson("/api/v1/competitions/$id/withdraw", [], $this->as())->assertStatus(409)->assertJsonPath('code', 'competition_not_pending');

        // Date passée entre-temps : les étapes 2 et 3 s'enregistrent, l'envoi est refusé
        $this->at('2026-10-21 09:00:00');
        $this->putJson("/api/v1/competitions/$id/steps/3", $this->step3(), $this->as())->assertOk();
        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())->assertStatus(422)->assertJsonPath('code', 'start_date_passed');
    }

    public function test_suppression_sans_code_secret_tant_que_non_publie(): void
    {
        $draft = $this->postJson('/api/v1/competitions', $this->step1(), $this->as())->json('competition.id');
        $this->deleteJson("/api/v1/competitions/$draft", [], $this->as())->assertOk();

        $pending = $this->submitted();
        $this->deleteJson("/api/v1/competitions/{$pending->id}", [], $this->as())->assertOk();

        $published = $this->submitted();
        app(CompetitionReviewService::class)->approve($this->admin, $published);
        $this->deleteJson("/api/v1/competitions/{$published->id}", [], $this->as())->assertStatus(428)->assertJsonPath('code', 'confirmation_required');
        $this->deleteJson("/api/v1/competitions/{$published->id}", [], $this->as(null, ['X-Confirm-Pin' => '2580']))->assertOk();
    }

    // ── Décision de l'admin ───────────────────────────────────

    public function test_admin_approuve_le_maracana(): void
    {
        $competition = $this->submitted();
        $draft = Competition::findOrFail($this->postJson('/api/v1/competitions', $this->step1(), $this->as())->json('competition.id'));

        // Onglet « À valider » : seulement les Maracanas envoyés ; alerte sur l'accueil
        $this->flushSession();
        $this->actingAs($this->admin, 'web');
        Livewire::test(\App\Filament\Resources\Competitions\Pages\ListCompetitions::class, ['activeTab' => 'to_review'])
            ->assertCanSeeTableRecords([$competition])->assertCanNotSeeTableRecords([$draft]);
        $alerts = fn () => array_column(app(\App\Services\Admin\SystemHealth::class)->alerts(), 'level', 'message');
        $late = '1 Maracana(s) en attente depuis plus de 24 h : la réponse promise à l\'organisateur est en retard.';
        $this->assertSame('warning', $alerts()['1 Maracana(s) à valider.']);
        $this->assertArrayNotHasKey($late, $alerts());

        // Réponse promise sous 24 h : en retard après, signalé en rouge
        $this->at('2026-10-18 10:00:00');
        $this->assertSame('danger', $alerts()[$late]);
        $this->assertTrue($competition->refresh()->isReviewOverdue());
        $this->flushSession();
        $this->actingAs($this->admin, 'web');
        Livewire::test(\App\Filament\Resources\Competitions\Pages\ListCompetitions::class, ['activeTab' => 'to_review'])
            ->assertTableColumnStateSet('review_due', '18/10 10:00', $competition);

        $this->adminPage($competition)->assertActionVisible('approve')->assertActionHidden('verify')
            ->callAction('approve')->assertNotified('Maracana approuvé : les inscriptions sont ouvertes.');

        $competition->refresh();
        $this->assertSame(['registration_open', true], [$competition->status, $competition->is_verified]);
        $this->assertSame('competition_approved', AdminAction::sole()->action);
        $this->assertSame([CompetitionReview::APPROVED, $this->admin->id], [CompetitionReview::sole()->decision, CompetitionReview::sole()->admin_id]);
        $notification = AppNotification::sole();
        $this->assertSame(['competition_approved', $this->organizer->id, ['competition_id' => $competition->id]], [$notification->type, $notification->user_id, $notification->data]);

        // Visible de tous ; plus modifiable (sauf le déroulement)
        $this->guest();
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()->assertJsonMissingPath('competition.review');
        $this->getJson('/api/v1/competitions')->assertJsonCount(1, 'competitions.data');
        $this->getJson("/api/v1/competitions/{$competition->id}", $this->as())->assertJsonPath('competition.completed_step', null);
        $this->postJson("/api/v1/competitions/{$competition->id}", ['matches_per_day' => 2, 'name' => 'X'], $this->as())
            ->assertStatus(409)->assertJsonPath('code', 'competition_not_editable');
    }

    public function test_refus_avec_motif_puis_echec_apres_5_renvois(): void
    {
        $competition = $this->submitted();

        $this->adminPage($competition)
            ->callAction('reject', data: ['reason' => 'other'])->assertHasActionErrors(['message' => 'required_if']);
        $this->adminPage($competition)
            ->callAction('reject', data: ['reason' => 'inappropriate_poster', 'step' => 3, 'message' => 'Retirez le numéro de téléphone.'])
            ->assertNotified('Maracana refusé : l\'organisateur est prévenu.');

        $this->getJson("/api/v1/competitions/{$competition->id}", $this->as())->assertOk()
            ->assertJsonPath('competition.status', 'draft')
            ->assertJsonPath('competition.review.resubmits_left', 5)
            ->assertJsonPath('competition.review.rejection', [
                'reason' => 'inappropriate_poster', 'reason_label' => 'Affiche inappropriée', 'message' => 'Retirez le numéro de téléphone.',
                'step' => 3, 'rejected_at' => '2026-10-17T10:00:00+00:00',
            ]);
        $notification = AppNotification::sole();
        $this->assertSame('competition_rejected', $notification->type);
        $this->assertSame(['competition_id' => $competition->id, 'reason' => 'inappropriate_poster', 'message' => 'Retirez le numéro de téléphone.', 'resubmits_left' => '5', 'step' => '3'], $notification->data);

        // 5 renvois : le 5e refusé rend le Maracana échoué
        $reviews = app(CompetitionReviewService::class);
        foreach ([4, 3, 2, 1, 0] as $left) {
            $this->postJson("/api/v1/competitions/{$competition->id}/submit", [], $this->as())->assertOk();
            $reviews->reject($this->admin, $competition->refresh(), 'incomplete_info');
            if ($left > 0) {
                $this->assertSame(['draft', $left], [$competition->status, $competition->resubmitsLeft()]);
            }
        }

        $this->assertSame([Competition::FAILED, 6], [$competition->status, $competition->rejections_count]);
        $this->assertSame('competition_failed', AppNotification::latest('created_at')->latest('id')->first()->type);
        $this->assertSame('competition_failed', AdminAction::latest('id')->first()->action);
        $this->getJson("/api/v1/competitions/{$competition->id}", $this->as())
            ->assertJsonPath('competition.status', 'failed')->assertJsonPath('competition.review.resubmits_left', 0)
            ->assertJsonPath('competition.review.failed_at', '2026-10-17T10:00:00+00:00');
        $this->postJson("/api/v1/competitions/{$competition->id}/submit", [], $this->as())->assertStatus(422)->assertJsonPath('code', 'competition_failed');
        $this->putJson("/api/v1/competitions/{$competition->id}/steps/1", $this->step1(), $this->as())->assertStatus(409);
        $this->assertSame(6, CompetitionReview::count()); // 1 refus + 5 renvois refusés (le refus sans précision n'a rien enregistré)
    }

    // ── Tâche planifiée ───────────────────────────────────────

    public function test_refus_automatique_et_brouillons_abandonnes(): void
    {
        $pending = $this->submitted();
        $draft = Competition::findOrFail($this->postJson('/api/v1/competitions', $this->step1(['start_date' => '2026-12-01']), $this->as())->json('competition.id'));

        // 8 jours plus tard : brouillon prévenu une seule fois
        $this->at('2026-10-25 11:00:00');
        $this->artisan('competitions:review-maintenance')->assertSuccessful();
        $this->artisan('competitions:review-maintenance')->assertSuccessful();
        $warning = AppNotification::where('type', 'draft_expiring')->sole();
        $this->assertSame(['competition_id' => $draft->id, 'expires_at' => '2026-10-27T10:00:00+00:00'], $warning->data);

        // 10 jours : supprimé
        $this->at('2026-10-27 11:00:00');
        $this->artisan('competitions:review-maintenance')->assertSuccessful();
        $this->assertNull(Competition::find($draft->id));

        // Toujours en attente le jour du début : refus automatique, non compté
        $this->at('2026-11-01 08:00:00');
        $this->artisan('competitions:review-maintenance')->assertSuccessful();
        $pending->refresh();
        $this->assertSame(['draft', Competition::START_DATE_PASSED, 1, 0], [$pending->status, $pending->rejection_reason, $pending->rejection_step, $pending->rejections_count]);
        $this->assertSame('start_date_passed', AppNotification::where('type', 'competition_rejected')->sole()->data['reason']);
        $this->assertNull(CompetitionReview::sole()->admin_id);
    }

    public function test_interrupteur_eteint_publication_directe(): void
    {
        config(['competitions.review_required' => false]);
        $id = $this->completeDraft();

        $this->getJson("/api/v1/competitions/$id", $this->as())->assertJsonPath('competition.draft_expires_at', null);
        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())->assertOk()
            ->assertJsonPath('competition.status', 'registration_open')
            ->assertJsonPath('message', 'Maracana publié : les inscriptions sont ouvertes.');

        // Comme aujourd'hui : modifiable après publication, tâche planifiée inactive
        $this->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'name' => 'Autre nom'], $this->as())->assertOk();
        $this->artisan('competitions:review-maintenance')->expectsOutput('Validation des Maracanas désactivée : rien à faire.')->assertSuccessful();
    }

    // ── Récapitulatif pour l'admin ────────────────────────────

    public function test_l_admin_voit_tout_le_recapitulatif_d_un_maracana_en_attente(): void
    {
        $competition = $this->submitted();
        $this->actingAs($this->admin, 'web');

        $this->get("/admin/competitions/{$competition->id}")->assertOk()
            ->assertSeeInOrder(['Récapitulatif', 'Validation', 'Historique'])
            ->assertDontSee('Cartons jaunes')                       // pas de statistiques vides
            ->assertSee('Répondre avant')->assertSee('18/10/2026 à 10:00')
            ->assertSee('Maracana de Ouaga')->assertSee('Stade municipal')->assertSee('dimanche 1 novembre 2026')
            ->assertSee('8 équipes')->assertSee('2 groupes de 4, puis phase finale')->assertSee('5 joueurs')->assertSee('5 000 FCFA')
            ->assertSee('Samedi, Dimanche')->assertSee('2 matchs par jour')
            ->assertSeeInOrder(['Match 1', '16h00 à 17h30', 'Match 2', '18h00 à 19h30'])
            ->assertSeeInOrder(['1er', '100 000 FCFA', '2e', 'Trophée', 'Offert par la mairie'])
            ->assertSeeInOrder(['Planning prévu', 'Phase de groupes', '12 matchs', 'Demi-finales', 'Petite finale', 'Finale'])
            ->assertSee('Voir le calendrier jour par jour')->assertSee('Groupe A');

        // Même planning que celui enregistré (fin estimée) et que l'app
        $recap = app(\App\Services\Admin\CompetitionRecap::class)->build($competition->fresh());
        $this->assertNull($recap['forecast']['error']);
        $this->assertSame(16, $recap['forecast']['total_matches']); // 12 en poules + 2 demies + petite finale + finale
        $this->assertSame([], $recap['missing_steps']);
    }

    public function test_recapitulatif_d_un_brouillon_incomplet(): void
    {
        $id = $this->postJson('/api/v1/competitions', $this->step1(), $this->as())->assertCreated()->json('competition.id');
        $this->actingAs($this->admin, 'web');

        $this->get("/admin/competitions/$id")->assertOk()
            ->assertSee('Brouillon incomplet')->assertSee('Planning pas encore renseigné (étape 2).')
            ->assertSee('Aucune récompense saisie.')->assertDontSee('Répondre avant');
    }

    // ── Suppression par l'admin ──────────────────────────────

    public function test_admin_supprime_un_maracana_en_attente_avec_motif(): void
    {
        Storage::fake('public');
        $competition = $this->submitted();
        Storage::disk('public')->put('posters/affiche.jpg', 'x');
        $competition->forceFill(['poster_image' => 'posters/affiche.jpg'])->save();

        $this->adminPage($competition)
            ->callAction('delete', ['reason' => 'duplicate', 'message' => 'Existe déjà : Coupe de Ouaga.'])
            ->assertHasNoActionErrors()
            ->assertRedirect('/admin/competitions');

        $this->assertNull(Competition::find($competition->id));
        $this->assertSame(0, CompetitionReview::count());
        Storage::disk('public')->assertMissing('posters/affiche.jpg');

        $action = AdminAction::sole();
        $this->assertSame(['competition_deleted', 'Maracana de Ouaga', $this->admin->id], [$action->action, $action->subject_label, $action->admin_id]);
        $this->assertSame(['reason' => 'duplicate', 'message' => 'Existe déjà : Coupe de Ouaga.', 'status' => 'pending_review', 'organizer' => 'Orga'], $action->details);

        $notification = AppNotification::sole();
        $this->assertSame([$this->organizer->id, 'competition_deleted', 'Maracana supprimé'], [$notification->user_id, $notification->type, $notification->title]);
        $this->assertSame('Ton Maracana Maracana de Ouaga a été supprimé par l\'équipe Top Maracana : Doublon. Existe déjà : Coupe de Ouaga.', $notification->body);
        $this->assertSame(['competition_id' => $competition->id, 'competition_name' => 'Maracana de Ouaga', 'reason' => 'duplicate',
            'message' => 'Existe déjà : Coupe de Ouaga.'], $notification->data);

        // Disparu partout, y compris chez l'organisateur
        $this->getJson('/api/v1/competitions/my', $this->as())->assertOk()->assertJsonCount(0, 'competitions');
        $this->getJson("/api/v1/competitions/{$competition->id}", $this->as())->assertNotFound();
    }

    public function test_regles_de_suppression_par_l_admin(): void
    {
        $reviews = app(CompetitionReviewService::class);
        $draft = Competition::findOrFail($this->completeDraft());

        // Motif « Autre » sans précision, motif inconnu : refusés
        $this->assertDeletionRefused(fn () => $reviews->delete($this->admin, $draft, 'other', '  '), 'Précise le motif');
        $this->assertDeletionRefused(fn () => $reviews->delete($this->admin, $draft, 'spam'), 'Motif de suppression inconnu');

        // Brouillon : supprimé par un administrateur Maracanas, motif seul
        $maracanas = User::forceCreate(['name' => 'Awa', 'email' => 'awa@top-maracana.test', 'password' => Hash::make('abc123'),
            'role' => 'admin', 'admin_role' => User::ADMIN_COMPETITIONS]);
        $reviews->delete($maracanas, $draft, 'test');
        $this->assertNull(Competition::find($draft->id));
        $this->assertStringEndsWith(': Maracana de test.', AppNotification::sole()->body);
        $this->assertSame('Maracana de test', AppNotification::sole()->data['message']);
        $this->assertDeletionRefused(fn () => $reviews->delete($this->admin, $draft, 'test'), 'déjà été supprimé');

        // Publié : jamais supprimé par l'admin (bouton absent, service refuse)
        $published = $this->submitted();
        $reviews->approve($this->admin, $published);
        $this->adminPage($published->fresh())->assertActionHidden('delete');
        $this->assertDeletionRefused(fn () => $reviews->delete($this->admin, $published->fresh(), 'duplicate'), 'Seul un brouillon ou un Maracana en attente');
        $this->assertNotNull(Competition::find($published->id));
    }

    private function assertDeletionRefused(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail("Refus attendu : $message");
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString($message, collect($e->errors())->flatten()->first());
        }
    }

    // ── E-mail aux admins ─────────────────────────────────────

    public function test_email_aux_admins_qui_valident_a_chaque_envoi(): void
    {
        Mail::fake();
        config(['admin.principal_email' => 'admin@top-maracana.test']);
        $maracanas = User::forceCreate(['name' => 'Awa', 'email' => 'awa@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin', 'admin_role' => User::ADMIN_COMPETITIONS]);
        User::forceCreate(['name' => 'Inactif', 'email' => 'inactif@top-maracana.test', 'password' => Hash::make('abc123'), 'role' => 'admin',
            'admin_role' => User::ADMIN_COMPETITIONS, 'blocked_at' => now()]);

        $competition = $this->submitted();

        Mail::assertQueuedCount(2);
        Mail::assertQueued(CompetitionSubmittedMail::class, fn ($mail) => $mail->hasTo('admin@top-maracana.test') && $mail->adminName === 'Admin');
        Mail::assertQueued(CompetitionSubmittedMail::class, function (CompetitionSubmittedMail $mail) use ($maracanas, $competition) {
            return $mail->hasTo($maracanas->email)
                && $mail->hasSubject('Maracana à valider : Maracana de Ouaga')
                && $mail->details['organizer'] === 'Orga' && $mail->details['phone'] === '+22670000001'
                && $mail->details['start_date'] === '01/11/2026' && $mail->details['due_at'] === '18/10 à 10:00'
                && str_ends_with($mail->details['url'], "/admin/competitions/{$competition->id}");
        });

        // Renvoi après refus : sujet et motif du dernier refus
        app(CompetitionReviewService::class)->reject($this->admin, $competition, 'other', 'Affiche floue', 1);
        $this->postJson("/api/v1/competitions/{$competition->id}/submit", [], $this->as())->assertOk();

        Mail::assertQueued(CompetitionSubmittedMail::class, fn ($mail) => $mail->hasSubject('Renvoi à valider : Maracana de Ouaga')
            && $mail->details['submission'] === 2 && $mail->details['last_refusal'] === 'Autre : Affiche floue');
        Mail::assertQueuedCount(4);
    }

    public function test_email_rendu_et_desactivable(): void
    {
        $competition = $this->submitted();
        $html = unserialize(serialize(new CompetitionSubmittedMail($competition, 'Awa')))->render(); // passe par la file d'attente
        $this->assertStringContainsString('Salut Awa,', $html);
        $this->assertStringContainsString('Un nouveau Maracana attend ta validation.', $html);
        $this->assertStringContainsString('Répondre avant', $html);
        $this->assertStringContainsString('18/10 à 10:00', $html);
        $this->assertStringContainsString('Ouvrir le Maracana dans le tableau de bord', $html);

        Mail::fake();
        config(['admin.review_emails' => false]);
        $this->postJson("/api/v1/competitions/{$competition->id}/withdraw", [], $this->as())->assertOk();
        $this->postJson("/api/v1/competitions/{$competition->id}/submit", [], $this->as())->assertOk();
        Mail::assertNothingQueued();

        // Renvoyé après un retrait (jamais refusé) : pas présenté comme « corrigé après refus »
        $html = (new CompetitionSubmittedMail($competition->fresh(), 'Awa'))->render();
        $this->assertStringContainsString('retiré par son organisateur, a été renvoyé', $html);
        $this->assertStringNotContainsString('refusé', $html);
        $this->assertSame('Maracana à valider : Maracana de Ouaga', (new CompetitionSubmittedMail($competition->fresh(), 'Awa'))->envelope()->subject);

        // Sans validation exigée : publication directe, aucun e-mail
        config(['admin.review_emails' => true, 'competitions.review_required' => false]);
        $id = $this->completeDraft(['name' => 'Autre']);
        $this->postJson("/api/v1/competitions/$id/submit", [], $this->as())->assertOk();
        Mail::assertNothingQueued();
    }

    // ── E-mails à l'organisateur (adresse vérifiée) ───────────

    private function organizerMails(): array
    {
        $subjects = [];
        Mail::assertQueued(SimpleMail::class, function (SimpleMail $mail) use (&$subjects) {
            if ($mail->hasTo('moussa@gmail.com')) {
                $subjects[] = $mail->letter['subject'];
            }

            return true;
        });

        return $subjects;
    }

    public function test_e_mails_a_l_organisateur_avec_adresse_verifiee(): void
    {
        Mail::fake();
        $this->organizer->forceFill(['name' => 'Moussa Traoré', 'email' => 'moussa@gmail.com', 'email_verified_at' => now()])->save();
        $reviews = app(CompetitionReviewService::class);

        $competition = $this->submitted();
        Mail::assertQueued(SimpleMail::class, fn (SimpleMail $mail) => $mail->hasTo('moussa@gmail.com')
            && $mail->letter['subject'] === 'Ton Maracana « Maracana de Ouaga » est bien reçu'
            && $mail->letter['details'] === ['Envoyé le' => '17/10 à 10:00', 'Réponse au plus tard' => '18/10 à 10:00']);

        $reviews->reject($this->admin, $competition->refresh(), 'other', 'Affiche floue', 1);
        Mail::assertQueued(SimpleMail::class, fn (SimpleMail $mail) => $mail->letter['subject'] === 'Ton Maracana « Maracana de Ouaga » est à corriger'
            && $mail->letter['details']['Motif'] === 'Autre' && $mail->letter['details']['Message de l\'équipe'] === 'Affiche floue'
            && $mail->letter['details']['Renvois restants'] === '5');

        $this->postJson("/api/v1/competitions/{$competition->id}/submit", [], $this->as())->assertOk();
        Mail::assertQueued(SimpleMail::class, fn (SimpleMail $mail) => $mail->letter['title'] === 'Ton Maracana corrigé est bien reçu'
            && ($mail->letter['details']['Renvois restants'] ?? null) === '5');

        $reviews->approve($this->admin, $competition->refresh());
        $other = Competition::findOrFail($this->completeDraft(['name' => 'Coupe test']));
        $reviews->delete($this->admin, $other, 'test');

        $this->assertSame([
            'Ton Maracana « Maracana de Ouaga » est bien reçu',
            'Ton Maracana « Maracana de Ouaga » est à corriger',
            'Ton Maracana « Maracana de Ouaga » est bien reçu',
            'Ton Maracana « Maracana de Ouaga » est validé',
            'Ton Maracana « Coupe test » a été supprimé',
        ], $this->organizerMails());

        // Rendu : simple, sans bouton, avec le pied de page
        Mail::assertQueued(SimpleMail::class, function (SimpleMail $mail) {
            if ($mail->letter['title'] !== 'Ton Maracana a été supprimé') {
                return false;
            }
            $html = $mail->render();
            $this->assertStringContainsString('Salut Moussa,', $html);
            $this->assertStringContainsString('#B91C1C', $html);
            $this->assertStringNotContainsString('<a href', $html);
            $this->assertStringContainsString('retire-la dans Mon profil', $html);

            return true;
        });
    }

    public function test_pas_d_e_mail_sans_adresse_verifiee(): void
    {
        $this->organizer->forceFill(['email' => 'ancien@gmail.com'])->save(); // ancien compte, jamais vérifié
        $competition = $this->submitted();
        Mail::fake();
        app(CompetitionReviewService::class)->approve($this->admin, $competition->refresh());

        Mail::assertNotQueued(SimpleMail::class);
        $this->assertSame(1, AppNotification::where('type', 'competition_approved')->count()); // la notification part quand même
    }
}
