<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\MatchCorrection;
use App\Models\MatchGoal;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use App\Support\FrenchDate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class MatchCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    /** Push envoyés : [token, titre, corps, data] */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-10-17 10:00:00');
        $this->mock(FcmService::class, fn ($m) => $m->shouldReceive('send')->andReturnUsing(function (...$args) {
            $this->pushes[] = $args;
        }));
        $this->organizer = $this->user('orga@test.com', 'organizer');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── Outils ───────────────────────────────────────────────

    private function at(string $datetime): void
    {
        Carbon::setTestNow($datetime);
        CarbonImmutable::setTestNow($datetime);
    }

    private function user(string $email, string $role): User
    {
        return User::forceCreate(['name' => $email, 'email' => $email, 'password' => Hash::make('password'), 'role' => $role]);
    }

    private function as(User $user): array
    {
        // Les requêtes d'un test partagent l'application : repartir d'un guard JWT vierge
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user)];
    }

    /** Maracana lancé : équipes de 3 inscrits (1 gardien + 2 joueurs), sam + dim, 16h et 18h, dès le 1er novembre */
    private function launched(int $teamCount, array $settings = []): Competition
    {
        $competition = Competition::create($settings + [
            'organizer_id' => $this->organizer->id, 'name' => 'Maracana de Ouaga', 'location' => 'Ouaga',
            'start_date' => '2026-11-01', 'max_teams' => $teamCount, 'players_per_team' => 3,
            'matches_per_day' => 2, 'status' => 'registration_open',
        ]);
        $competition->days()->create(['day_of_week' => 6]);
        $competition->days()->create(['day_of_week' => 0]);
        $competition->timeSlots()->create(['start_time' => '16:00', 'end_time' => '17:30']);
        $competition->timeSlots()->create(['start_time' => '18:00', 'end_time' => '19:30']);

        for ($i = 1; $i <= $teamCount; $i++) {
            $team = Team::create(['manager_id' => $this->user("manager$i@test.com", 'team_manager')->id, 'name' => "Équipe $i"]);
            $team->players()->create(['full_name' => "Gardien $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);
            $team->players()->create(['full_name' => "Avant $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
            $team->players()->create(['full_name' => "Milieu $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
            $registration = Registration::create(['competition_id' => $competition->id, 'team_id' => $team->id, 'status' => 'pending']);
            $registration->players()->attach($team->players()->pluck('id'));
            $this->patchJson("/api/v1/registrations/{$registration->id}/approve", [], $this->as($this->organizer))->assertOk();
        }

        return $competition->fresh();
    }

    private function matchesOf(Competition $competition, string $round = 'group')
    {
        return GameMatch::where('competition_id', $competition->id)->where('round_type', $round)
            ->orderBy('match_date')->orderBy('match_time')->get();
    }

    private function player(string $teamId, string $prefix): Player
    {
        return Player::where('team_id', $teamId)->where('full_name', 'like', "$prefix%")->firstOrFail();
    }

    private function start(GameMatch $match)
    {
        return $this->postJson("/api/v1/matches/{$match->id}/start", [], $this->as($this->organizer));
    }

    private function event(GameMatch $match, array $body)
    {
        return $this->postJson("/api/v1/matches/{$match->id}/events", $body, $this->as($this->organizer));
    }

    private function close(GameMatch $match)
    {
        return $this->postJson("/api/v1/matches/{$match->id}/close", [], $this->as($this->organizer));
    }

    /** Démarre, marque (buts non attribués) et clôture : renvoie la réponse de clôture */
    private function play(GameMatch $match, int $home, int $away)
    {
        $this->start($match)->assertOk();
        foreach ([[$match->home_team_id, $home], [$match->away_team_id, $away]] as [$teamId, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $this->event($match, ['type' => 'goal', 'team_id' => $teamId, 'minute' => 10 + $i])->assertCreated();
            }
        }

        return $this->close($match)->assertOk();
    }

    // ── Démarrage, minute, événements ─────────────────────────

    public function test_demarrage_minute_calculee_et_format_des_evenements(): void
    {
        $match = $this->matchesOf($this->launched(4))->first();
        $this->at('2026-11-01 16:00:00');

        $this->start($match)->assertOk()
            ->assertJsonPath('message', 'Match démarré.')
            ->assertJsonPath('match.status', 'ongoing')
            ->assertJsonPath('match.started_at', '2026-11-01T16:00:00.000000Z')
            ->assertJsonPath('match.current_minute', 1);

        $this->at('2026-11-01 16:10:30');
        $scorer = $this->player($match->home_team_id, 'Avant');
        $response = $this->event($match, ['type' => 'goal', 'player_id' => $scorer->id])->assertCreated()
            ->assertJsonPath('message', 'But enregistré.')
            ->assertJsonPath('event.minute', 11)
            ->assertJsonPath('event.player', ['id' => $scorer->id, 'full_name' => $scorer->full_name])
            ->assertJsonPath('match.score', ['home' => 1, 'away' => 0])
            ->assertJsonPath('match.result.home_score', 1)
            ->assertJsonPath('match.current_minute', 11);

        $this->assertSame(['id', 'type', 'minute', 'player', 'team_id', 'own_goal'], array_keys($response->json('event')));
        $this->assertSame($response->json('event'), $response->json('match.events.0'));

        // Lecture publique : sélectionnés de chaque équipe (3 chacun, gardien en premier)
        $this->getJson("/api/v1/matches/{$match->id}")->assertOk()
            ->assertJsonCount(3, 'match.selected_players.home')
            ->assertJsonPath('match.selected_players.home.0.is_goalkeeper', true)
            ->assertJsonPath('match.events.0.type', 'goal');
    }

    public function test_but_non_attribue_et_contre_son_camp(): void
    {
        $match = $this->matchesOf($this->launched(4))->first();
        $this->start($match)->assertOk();

        $this->event($match, ['type' => 'goal', 'team_id' => $match->away_team_id, 'minute' => 5])->assertCreated()
            ->assertJsonPath('event.player', null)
            ->assertJsonPath('event.team_id', $match->away_team_id);

        // Contre son camp d'un joueur de l'équipe à domicile : le but compte pour l'extérieur
        $defender = $this->player($match->home_team_id, 'Milieu');
        $this->event($match, ['type' => 'goal', 'player_id' => $defender->id, 'own_goal' => true, 'minute' => 30])->assertCreated()
            ->assertJsonPath('event.own_goal', true)
            ->assertJsonPath('event.team_id', $match->away_team_id)
            ->assertJsonPath('event.player.id', $defender->id)
            ->assertJsonPath('match.score', ['home' => 0, 'away' => 2]);

        $this->event($match, ['type' => 'goal', 'team_id' => $match->home_team_id, 'own_goal' => true])->assertStatus(422)
            ->assertJsonPath('message', 'Un but contre son camp doit préciser le joueur.');
        $this->event($match, ['type' => 'goal'])->assertStatus(422)
            ->assertJsonPath('message', 'Indiquez le buteur, ou l\'équipe pour un but non attribué.');
    }

    public function test_cartons_joueur_non_inscrit_et_suppression(): void
    {
        $match = $this->matchesOf($this->launched(4))->first();
        $this->start($match)->assertOk();
        $player = $this->player($match->home_team_id, 'Avant');

        $this->event($match, ['type' => 'yellow_card', 'player_id' => $player->id, 'minute' => 20])->assertCreated()
            ->assertJsonPath('event.type', 'yellow_card')->assertJsonPath('event.team_id', $match->home_team_id);
        $this->event($match, ['type' => 'red_card', 'player_id' => $player->id, 'minute' => 25])->assertCreated();
        $this->event($match, ['type' => 'red_card', 'player_id' => $player->id, 'minute' => 26])->assertStatus(422)
            ->assertJsonPath('message', 'Ce joueur a déjà reçu un carton rouge.');

        $notSelected = Player::create(['team_id' => $match->home_team_id, 'full_name' => 'Remplaçant', 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
        $this->event($match, ['type' => 'goal', 'player_id' => $notSelected->id, 'minute' => 30])->assertStatus(422)
            ->assertJsonPath('message', 'Ce joueur ne fait pas partie des joueurs inscrits pour ce match.');

        $goal = $this->event($match, ['type' => 'goal', 'player_id' => $player->id, 'minute' => 40])->json('event');
        $this->deleteJson("/api/v1/matches/{$match->id}/events/{$goal['id']}", [], $this->as($this->organizer))->assertOk()
            ->assertJsonPath('message', 'Événement supprimé.')
            ->assertJsonPath('event.id', $goal['id'])
            ->assertJsonPath('match.score', ['home' => 0, 'away' => 0])
            ->assertJsonCount(2, 'match.events');

        $this->deleteJson("/api/v1/matches/{$match->id}/events/{$goal['id']}", [], $this->as($this->organizer))->assertNotFound();
        $this->assertSame(0, MatchCorrection::count()); // pas une correction : le match est en cours
    }

    public function test_regles_de_demarrage_anciennes_routes_et_autorisation(): void
    {
        $competition = $this->launched(4);
        [$first, $second, $third] = $this->matchesOf($competition)->all();
        $player = $this->player($first->home_team_id, 'Avant');

        $this->event($first, ['type' => 'goal', 'player_id' => $player->id, 'minute' => 3])->assertStatus(422)
            ->assertJsonPath('message', 'Ce match n\'a pas encore commencé : démarrez-le avant d\'enregistrer un événement.');

        // Ancienne route : démarre automatiquement le match
        $this->postJson("/api/v1/matches/{$first->id}/goals", ['player_id' => $player->id, 'minute' => 3], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('scorer', $player->full_name)->assertJsonPath('match.status', 'ongoing');
        $this->start($first)->assertStatus(422)->assertJsonPath('message', 'Ce match a déjà commencé.');

        // Ancienne clôture d'un match jamais démarré : acceptée
        $this->close($second)->assertOk()->assertJsonPath('match.status', 'played');

        // Un autre organisateur : 403 partout
        $intruder = $this->user('intrus@test.com', 'organizer');
        foreach ([
            fn () => $this->postJson("/api/v1/matches/{$third->id}/start", [], $this->as($intruder)),
            fn () => $this->postJson("/api/v1/matches/{$first->id}/events", ['type' => 'goal', 'team_id' => $first->home_team_id], $this->as($intruder)),
            fn () => $this->deleteJson("/api/v1/matches/{$first->id}/events/00000000-0000-0000-0000-000000000000", [], $this->as($intruder)),
            fn () => $this->postJson("/api/v1/matches/{$first->id}/close", [], $this->as($intruder)),
        ] as $request) {
            $request()->assertForbidden()->assertJsonPath('message', 'Seul l\'organisateur peut gérer ce match.');
        }

        // Compétition plus en cours : démarrage refusé
        $competition->update(['status' => 'registration_open']);
        $this->start($third)->assertStatus(422);
    }

    public function test_messages_de_validation_en_francais(): void
    {
        $match = $this->matchesOf($this->launched(4))->first();

        $this->event($match, ['minute' => 'abc'])->assertStatus(422)
            ->assertJsonValidationErrors(['type' => 'Le type d\'événement est obligatoire.', 'minute' => 'La minute doit être un nombre entier.']);
        $this->postJson("/api/v1/matches/{$match->id}/goals", ['player_id' => $this->player($match->home_team_id, 'Avant')->id], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonValidationErrors(['minute' => 'La minute est obligatoire.']);
        $this->postJson("/api/v1/matches/{$match->id}/penalties", ['home_penalty' => -1], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonValidationErrors(['away_penalty' => 'obligatoire', 'home_penalty' => 'négatifs']);
    }

    // ── Clôture, classement, phase finale ─────────────────────

    public function test_cloture_classement_et_resultat_aux_capitaines(): void
    {
        $match = $this->matchesOf($this->launched(4))->first();

        $this->play($match, 2, 1)->assertJsonPath('next_step', null)
            ->assertJsonPath('home_score', 2)->assertJsonPath('match.status', 'played');

        $standing = fn ($team) => DB::table('group_team')->where('team_id', $team)->first();
        $this->assertSame(3, $standing($match->home_team_id)->points);
        $this->assertSame(-1, $standing($match->away_team_id)->goal_difference);

        $home = $match->homeTeam->name;
        $away = $match->awayTeam->name;
        $results = AppNotification::where('type', 'match_result')->get();
        $this->assertCount(2, $results);
        $this->assertSame("Victoire 2 – 1 contre $away.", $results->firstWhere('user_id', $match->homeTeam->manager_id)->body);
        $this->assertSame("Défaite 1 – 2 contre $home.", $results->firstWhere('user_id', $match->awayTeam->manager_id)->body);
        $this->assertSame('Maracana de Ouaga', $results->first()->title);

        // Push : match_id (chaîne) pour ouvrir directement le match
        $push = collect($this->pushes)->first(fn ($p) => $p[3]['type'] === 'match_result');
        $this->assertSame($match->id, $push[3]['match_id']);
        $this->assertSame($match->competition_id, $push[3]['competition_id']);
        $this->assertIsString($push[3]['match_id']);
    }

    public function test_phase_finale_next_step_et_tirs_au_but(): void
    {
        $competition = $this->launched(8);
        $groupMatches = $this->matchesOf($competition);

        foreach ($groupMatches->slice(0, -1) as $match) {
            $this->play($match, 1, 0)->assertJsonPath('next_step', null);
        }
        $this->play($groupMatches->last(), 1, 0)->assertJsonPath('next_step', 'semi');

        [$semi1, $semi2] = $this->matchesOf($competition, 'semi')->all();
        $notificationsBefore = AppNotification::where('type', 'match_result')->count();
        // Nul clôturé alors que l'autre demi n'est pas jouée : attend quand même ses tirs au but
        $this->play($semi1, 0, 0)->assertJsonPath('next_step', 'awaiting_penalties');
        $this->assertSame($notificationsBefore, AppNotification::where('type', 'match_result')->count());
        $this->postJson("/api/v1/matches/{$semi1->id}/penalties", ['home_penalty' => 5, 'away_penalty' => 4], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('next_step', null); // l'autre demi n'est pas encore jouée
        $notificationsBefore = AppNotification::where('type', 'match_result')->count();
        // Nul clôturé en attente des tirs au but : statut "played", tirs au but encore null
        $this->play($semi2, 1, 1)->assertJsonPath('next_step', 'awaiting_penalties')
            ->assertJsonPath('match.status', 'played')
            ->assertJsonPath('match.penalties', null);
        $this->assertSame($notificationsBefore, AppNotification::where('type', 'match_result')->count()); // pas encore départagé

        $this->postJson("/api/v1/matches/{$semi2->id}/penalties", ['home_penalty' => 4, 'away_penalty' => 3], $this->as($this->organizer))
            ->assertOk()
            ->assertJsonPath('next_step', 'final')
            ->assertJsonPath('match.penalties', ['home' => 4, 'away' => 3]);
        $this->assertStringContainsString('victoire aux tirs au but (4 – 3)',
            AppNotification::where('type', 'match_result')->where('user_id', $semi2->homeTeam->manager_id)
                ->where('data->match_id', $semi2->id)->firstOrFail()->body);

        $final = $this->matchesOf($competition, 'final')->first();
        $this->play($final, 3, 1)->assertJsonPath('next_step', 'finished');
        $this->assertSame('finished', $competition->fresh()->status);
        $this->assertSame($final->home_team_id, $competition->fresh()->winner_id);
    }

    // ── Corrections ───────────────────────────────────────────

    public function test_correction_d_un_match_de_poule_tracee_et_notifiee(): void
    {
        $match = $this->matchesOf($this->launched(4))->first();
        $this->play($match, 2, 1);

        // 2-1 → 2-2 : classement recalculé
        $this->event($match, ['type' => 'goal', 'team_id' => $match->away_team_id, 'minute' => 80])->assertCreated()
            ->assertJsonPath('message', 'Résultat corrigé.')
            ->assertJsonPath('match.score', ['home' => 2, 'away' => 2]);
        $this->assertSame(1, DB::table('group_team')->where('team_id', $match->home_team_id)->value('points'));
        $this->assertSame(1, DB::table('group_team')->where('team_id', $match->away_team_id)->value('points'));

        $correction = MatchCorrection::firstOrFail();
        $this->assertSame($this->organizer->id, $correction->user_id);
        $this->assertSame('event_added', $correction->action);
        $this->assertSame(['home' => 2, 'away' => 1], $correction->score_before);
        $this->assertSame(['home' => 2, 'away' => 2], $correction->score_after);

        $corrected = AppNotification::where('type', 'result_corrected')->get();
        $this->assertCount(2, $corrected);
        $this->assertSame("Résultat corrigé : {$match->homeTeam->name} 2 – 2 {$match->awayTeam->name}", $corrected->first()->body);
        $push = collect($this->pushes)->first(fn ($p) => $p[3]['type'] === 'result_corrected');
        $this->assertSame([$match->id, $match->competition_id], [$push[3]['match_id'], $push[3]['competition_id']]);

        // Carton corrigé : tracé, mais pas de nouvelle notification (résultat inchangé)
        $this->event($match, ['type' => 'yellow_card', 'player_id' => $this->player($match->home_team_id, 'Avant')->id, 'minute' => 85])->assertCreated();
        $this->assertSame(2, MatchCorrection::count());
        $this->assertSame(2, AppNotification::where('type', 'result_corrected')->count());
    }

    public function test_correction_de_poule_refusee_une_fois_la_phase_finale_programmee(): void
    {
        $competition = $this->launched(8);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        $match = $this->matchesOf($competition)->first();

        $this->event($match, ['type' => 'goal', 'team_id' => $match->away_team_id, 'minute' => 70])->assertStatus(422)
            ->assertJsonPath('message', 'La phase finale est déjà programmée : les résultats des poules ne peuvent plus être corrigés.');
        $this->assertSame(0, MatchCorrection::count());
        $this->assertSame(['home' => 1, 'away' => 0], $this->getJson("/api/v1/matches/{$match->id}")->json('match.score'));
    }

    public function test_correction_en_phase_finale_selon_le_tour_suivant(): void
    {
        $competition = $this->launched(8);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        [$semi1, $semi2] = $this->matchesOf($competition, 'semi')->all();

        // Demi 1 jouée 1-0, finale pas encore créée : changement de vainqueur autorisé
        $this->play($semi1, 1, 0);
        $homeGoal = collect($this->getJson("/api/v1/matches/{$semi1->id}")->json('match.events'))->firstWhere('type', 'goal');
        $this->deleteJson("/api/v1/matches/{$semi1->id}/events/{$homeGoal['id']}", [], $this->as($this->organizer))->assertOk();
        $this->event($semi1, ['type' => 'goal', 'team_id' => $semi1->away_team_id, 'minute' => 60])->assertCreated()
            ->assertJsonPath('match.score', ['home' => 0, 'away' => 1]);

        // Demi 2 jouée : la finale est créée avec le nouveau vainqueur de la demi 1
        $this->play($semi2, 2, 0)->assertJsonPath('next_step', 'final');
        $this->assertSame($semi1->away_team_id, $this->matchesOf($competition, 'final')->first()->home_team_id);

        // Finale programmée : changer le vainqueur de la demi 1 (0-1 → 1-1) est refusé…
        $this->event($semi1, ['type' => 'goal', 'team_id' => $semi1->home_team_id, 'minute' => 70])->assertStatus(422)
            ->assertJsonPath('message', 'Le tour suivant est déjà programmé avec ce vainqueur.');
        // … mais une correction qui garde le même vainqueur (0-1 → 0-2) est acceptée
        $this->event($semi1, ['type' => 'goal', 'team_id' => $semi1->away_team_id, 'minute' => 75])->assertCreated()
            ->assertJsonPath('match.score', ['home' => 0, 'away' => 2]);
    }

    // ── Prix ──────────────────────────────────────────────────

    // ── Résultat saisi d'un coup ──────────────────────────────

    private function submitResult(GameMatch $match, array $body)
    {
        return $this->putJson("/api/v1/matches/{$match->id}/result", $body + ['goals' => [], 'cards' => []], $this->as($this->organizer));
    }

    public function test_resultat_saisi_d_un_coup_puis_corrige(): void
    {
        $competition = $this->launched(4);
        $match = $this->matchesOf($competition)->first();
        $striker = $this->player($match->home_team_id, 'Avant');
        $rival = $this->player($match->away_team_id, 'Milieu');
        $this->at('2026-11-01 20:00:00'); // jour du match
        $goals = [
            ['team_id' => $match->home_team_id, 'player_id' => $striker->id, 'own_goal' => false],
            ['team_id' => $match->home_team_id, 'player_id' => $rival->id, 'own_goal' => true], // contre son camp d'un joueur extérieur : compte pour le domicile
            ['team_id' => $match->away_team_id, 'player_id' => null, 'own_goal' => false],        // but non attribué
        ];

        // Refus : rien n'est écrit
        $this->submitResult($match, ['home_score' => 3, 'away_score' => 1, 'goals' => $goals])
            ->assertStatus(422)->assertJsonPath('message', 'Le score ne correspond pas aux buts saisis.');
        $outsider = $this->player(Team::whereNotIn('id', [$match->home_team_id, $match->away_team_id])->value('id'), 'Avant');
        $this->submitResult($match, ['home_score' => 2, 'away_score' => 1, 'goals' => $goals, 'cards' => [['player_id' => $outsider->id, 'type' => 'yellow_card']]])
            ->assertStatus(422)->assertJsonPath('message', 'Carton n°1 : ce joueur ne fait pas partie des joueurs inscrits pour ce match.');
        $this->submitResult($match, ['home_score' => 1, 'away_score' => 1, 'goals' => [$goals[0], $goals[2]], 'home_penalty' => 4, 'away_penalty' => 3])
            ->assertStatus(422)->assertJsonPath('message', 'Les tirs au but ne sont pas autorisés en phase de groupes.');
        $this->submitResult($match, ['home_score' => 0, 'away_score' => 0, 'home_penalty' => 4])
            ->assertStatus(422)->assertJsonValidationErrors(['away_penalty' => 'deux équipes']);
        $this->assertSame('scheduled', $match->fresh()->status);
        $this->assertSame(0, MatchGoal::where('match_id', $match->id)->count());

        // Match programmé : enregistré et clôturé
        $this->submitResult($match, ['home_score' => 2, 'away_score' => 1, 'goals' => $goals, 'cards' => [['player_id' => $rival->id, 'type' => 'yellow_card']]])
            ->assertOk()
            ->assertJsonPath('message', 'Résultat enregistré.')
            ->assertJsonPath('next_step', null)
            ->assertJsonPath('match.status', 'played')
            ->assertJsonPath('match.score', ['home' => 2, 'away' => 1])
            ->assertJsonCount(4, 'match.events');
        $this->assertSame(3, DB::table('group_team')->where('team_id', $match->home_team_id)->value('points'));
        $this->assertTrue(collect($this->pushes)->contains(fn ($p) => $p[3]['type'] === 'match_result' && $p[3]['match_id'] === $match->id));

        // Match terminé : correction tracée, buts et cartons remplacés
        $this->submitResult($match, ['home_score' => 0, 'away_score' => 0])
            ->assertOk()
            ->assertJsonPath('message', 'Résultat corrigé.')
            ->assertJsonPath('match.score', ['home' => 0, 'away' => 0])
            ->assertJsonCount(0, 'match.events');
        $this->assertSame(1, DB::table('group_team')->where('team_id', $match->home_team_id)->value('points'));
        $this->assertSame('result_replaced', MatchCorrection::where('match_id', $match->id)->sole()->action);
        $this->assertTrue(collect($this->pushes)->contains(fn ($p) => $p[3]['type'] === 'result_corrected' && $p[3]['match_id'] === $match->id));
    }

    public function test_resultat_d_un_coup_en_phase_finale_avec_tirs_au_but(): void
    {
        $competition = $this->launched(8);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        [$semi1, $semi2] = $this->matchesOf($competition, 'semi')->all();
        $this->play($semi1, 2, 0);
        $this->at($semi2->match_date->toDateString() . ' 20:00:00');

        $draw = [['team_id' => $semi2->home_team_id], ['team_id' => $semi2->away_team_id]];
        // Tirs au but absents, incomplets ou égaux : 422 en français, rien n'est enregistré
        $this->submitResult($semi2, ['home_score' => 1, 'away_score' => 1, 'goals' => $draw])
            ->assertStatus(422)->assertJsonPath('message', 'Match nul en phase finale : indiquez les tirs au but des deux équipes.');
        $this->submitResult($semi2, ['home_score' => 1, 'away_score' => 1, 'goals' => $draw, 'home_penalty' => 4])
            ->assertStatus(422)->assertJsonPath('errors.away_penalty.0', 'Indiquez les tirs au but des deux équipes.');
        $this->submitResult($semi2, ['home_score' => 1, 'away_score' => 1, 'goals' => $draw, 'home_penalty' => 3, 'away_penalty' => 3])
            ->assertStatus(422)->assertJsonPath('message', 'Les tirs au but ne peuvent pas être nuls.');
        $this->submitResult($semi2, ['home_score' => 1, 'away_score' => 1, 'goals' => [['team_id' => $semi2->home_team_id, 'player_id' => $this->player($semi1->home_team_id, 'Avant')->id]]])
            ->assertStatus(422)->assertJsonPath('message', 'But n°1 : ce joueur ne fait pas partie des joueurs inscrits pour ce match.');

        $this->submitResult($semi2, ['home_score' => 1, 'away_score' => 1, 'goals' => $draw, 'home_penalty' => 4, 'away_penalty' => 3])
            ->assertOk()
            ->assertJsonPath('next_step', 'final')
            ->assertJsonPath('match.status', 'played')
            ->assertJsonPath('match.penalties', ['home' => 4, 'away' => 3]);
        // Vainqueur aux tirs au but qualifié pour la finale
        $this->assertSame($semi2->home_team_id, app(\App\Services\KnockoutService::class)->winnerOf($semi2->fresh('result')));
        $this->assertSame($semi2->home_team_id, $this->matchesOf($competition, 'final')->sole()->away_team_id);
    }

    public function test_resultat_refuse_avant_la_date_du_match(): void
    {
        $match = $this->matchesOf($this->launched(4))->first(); // 2026-11-01, on est le 2026-10-17
        $score = ['home_score' => 0, 'away_score' => 0];

        $this->at('2026-10-31 23:59:00');
        $this->submitResult($match, $score)->assertStatus(422)
            ->assertExactJson(['success' => false, 'code' => 'match_not_played_yet', 'message' => 'Ce match n\'a pas encore eu lieu.']);
        $this->assertSame('scheduled', $match->fresh()->status);

        // Interrupteur de simulation : sans effet en production
        config(['matches.allow_future_results' => true]);
        $this->app['env'] = 'production';
        $this->submitResult($match, $score)->assertStatus(422)->assertJsonPath('code', 'match_not_played_yet');

        // Hors production : le résultat passe avant la date
        $this->app['env'] = 'local';
        $this->submitResult($match, $score)->assertOk()->assertJsonPath('match.status', 'played');
        config(['matches.allow_future_results' => false]);

        // Une correction d'un match déjà terminé reste possible
        $this->submitResult($match, $score)->assertOk()->assertJsonPath('message', 'Résultat corrigé.');

        // Le jour du match, le résultat est accepté
        $next = $this->matchesOf($match->competition)->firstWhere('status', 'scheduled');
        $this->at($next->match_date->toDateString() . ' 00:00:00');
        $this->submitResult($next, $score)->assertOk()->assertJsonPath('message', 'Résultat enregistré.');
    }

    // ── Notification de début de phase finale ─────────────────

    public function test_phase_finale_lancee_notifie_organisateur_qualifies_et_elimines(): void
    {
        $competition = $this->launched(8);
        $groupMatches = $this->matchesOf($competition);

        $groupMatches->slice(0, -1)->each(fn ($m) => $this->play($m, 1, 0));
        $this->assertSame(0, AppNotification::where('type', 'knockout_started')->count()); // groupes pas finis

        $this->play($groupMatches->last(), 1, 0)->assertJsonPath('next_step', 'semi');

        $notifications = AppNotification::where('type', 'knockout_started')->get();
        $this->assertCount(9, $notifications); // organisateur + 4 qualifiés + 4 éliminés

        $organizer = $notifications->firstWhere('user_id', $this->organizer->id);
        $this->assertSame('Phase finale lancée', $organizer->title);
        $this->assertSame('Maracana de Ouaga : les demi-finales sont programmées.', $organizer->body);
        $this->assertSame($competition->id, $organizer->data['competition_id']);

        // Qualifiés : tour, adversaire, jour et heure
        $semi = $this->matchesOf($competition, 'semi')->first();
        $when = FrenchDate::day($semi->match_date) . ' à ' . FrenchDate::time($semi->match_time);
        $qualified = $notifications->firstWhere('user_id', $semi->homeTeam->manager_id);
        $this->assertSame('Bravo, tu es qualifié !', $qualified->title);
        $this->assertSame("Demi-finale contre {$semi->awayTeam->name}, $when.", $qualified->body);
        $this->assertSame(4, $notifications->where('title', 'Bravo, tu es qualifié !')->count());

        // Éliminés : les équipes approuvées absentes des demi-finales
        $semis = $this->matchesOf($competition, 'semi');
        $qualifiedTeams = $semis->pluck('home_team_id')->merge($semis->pluck('away_team_id'));
        $out = Team::whereIn('id', Registration::where('competition_id', $competition->id)->pluck('team_id'))->whereNotIn('id', $qualifiedTeams)->first();
        $eliminated = $notifications->firstWhere('user_id', $out->manager_id);
        $this->assertSame('Fin du parcours', $eliminated->title);
        $this->assertSame("{$out->name} s'arrête en phase de groupes. Merci d'avoir participé à Maracana de Ouaga !", $eliminated->body);
        $this->assertSame(4, $notifications->where('title', 'Fin du parcours')->count());

        // Push : type et competition_id (chaîne)
        $pushes = collect($this->pushes)->filter(fn ($p) => $p[3]['type'] === 'knockout_started');
        $this->assertCount(9, $pushes);
        $pushes->each(fn ($p) => $this->assertSame($competition->id, $p[3]['competition_id']));

        // Le tour suivant ne renvoie rien
        $this->matchesOf($competition, 'semi')->each(fn ($m) => $this->play($m, 1, 0));
        $this->assertSame(9, AppNotification::where('type', 'knockout_started')->count());
    }

    public function test_phase_finale_annonce_le_premier_tour_du_format(): void
    {
        $competition = $this->launched(16);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));

        $quarter = $this->matchesOf($competition, 'quarter')->first();
        $this->assertSame('Maracana de Ouaga : les quarts de finale sont programmés.',
            AppNotification::where('type', 'knockout_started')->where('user_id', $this->organizer->id)->sole()->body);
        $this->assertStringStartsWith("Quart de finale contre {$quarter->awayTeam->name}, ",
            AppNotification::where('type', 'knockout_started')->where('user_id', $quarter->homeTeam->manager_id)->sole()->body);
    }

    public function test_un_seul_groupe_pas_de_notification_de_phase_finale(): void
    {
        $this->matchesOf($competition = $this->launched(4))->each(fn ($m) => $this->play($m, 1, 0));

        $this->assertSame('finished', $competition->fresh()->status);
        $this->assertSame(0, AppNotification::where('type', 'knockout_started')->count());
    }

    // ── Notification de fin de tournoi ────────────────────────

    public function test_fin_du_tournoi_notifie_apres_les_tirs_au_but_de_la_finale(): void
    {
        $competition = $this->launched(8);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        $this->matchesOf($competition, 'semi')->each(fn ($m) => $this->play($m, 1, 0));
        $final = $this->matchesOf($competition, 'final')->sole();

        // Finale nulle : le tournoi n'est pas fini tant que les tirs au but ne sont pas saisis
        $this->play($final, 1, 1)->assertJsonPath('next_step', 'awaiting_penalties');
        $this->assertSame(0, AppNotification::where('type', 'competition_finished')->count());

        $this->postJson("/api/v1/matches/{$final->id}/penalties", ['home_penalty' => 3, 'away_penalty' => 4], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('next_step', 'finished');

        $notifications = AppNotification::where('type', 'competition_finished')->get();
        $this->assertCount(9, $notifications); // organisateur + 8 capitaines

        $winner = $final->awayTeam; // vainqueur aux tirs au but
        $this->assertSame($winner->id, $competition->fresh()->winner_id);

        $organizer = $notifications->firstWhere('user_id', $this->organizer->id);
        $this->assertSame('Maracana de Ouaga est terminé', $organizer->title);
        $this->assertSame("Vainqueur : {$winner->name}. Tu peux vérifier le palmarès.", $organizer->body);
        $this->assertSame($competition->id, $organizer->data['competition_id']);

        $champion = $notifications->firstWhere('user_id', $winner->manager_id);
        $this->assertSame('Champion ! 🏆', $champion->title);
        $this->assertSame("{$winner->name} remporte Maracana de Ouaga. Félicitations !", $champion->body);

        $finalist = $notifications->firstWhere('user_id', $final->homeTeam->manager_id);
        $this->assertSame('Maracana de Ouaga est terminé', $finalist->title);
        $this->assertSame("Vainqueur : {$winner->name}. Merci d'avoir participé !", $finalist->body);
        $this->assertSame(7, $notifications->where('body', "Vainqueur : {$winner->name}. Merci d'avoir participé !")->count());

        // Push : type et competition_id (chaîne)
        $pushes = collect($this->pushes)->filter(fn ($p) => $p[3]['type'] === 'competition_finished');
        $this->assertCount(9, $pushes);
        $pushes->each(fn ($p) => $this->assertSame($competition->id, $p[3]['competition_id']));
    }

    public function test_finale_gagnee_sans_tirs_au_but_notifie_une_seule_fois(): void
    {
        $competition = $this->launched(8);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        $this->matchesOf($competition, 'semi')->each(fn ($m) => $this->play($m, 1, 0));
        $final = $this->matchesOf($competition, 'final')->sole();

        $this->play($final, 2, 0)->assertJsonPath('next_step', 'finished');
        $this->assertSame(9, AppNotification::where('type', 'competition_finished')->count());

        // Une correction après la fin ne renvoie rien
        $this->event($final, ['type' => 'goal', 'team_id' => $final->home_team_id, 'minute' => 80])->assertCreated();
        $this->assertSame(9, AppNotification::where('type', 'competition_finished')->count());
    }

    // ── Petite finale ─────────────────────────────────────────

    /** Maracana à 8 équipes avec petite finale, demies jouées : [petite finale, finale] */
    private function lastTwoMatches(array $settings = []): array
    {
        $competition = $this->launched(8, $settings + ['has_third_place' => true]);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        $this->matchesOf($competition, 'semi')->each(fn ($m) => $this->play($m, 1, 0));

        return [$this->matchesOf($competition, 'third_place')->sole(), $this->matchesOf($competition, 'final')->sole()];
    }

    public function test_petite_finale_creee_avec_la_finale(): void
    {
        $competition = $this->launched(8, ['has_third_place' => true]);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        $announced = $competition->fresh()->end_date->toDateString();

        [$semi1, $semi2] = $this->matchesOf($competition, 'semi')->all();
        $this->play($semi1, 2, 0)->assertJsonPath('next_step', null);
        $this->assertSame(0, $this->matchesOf($competition, 'third_place')->count());
        $this->play($semi2, 0, 1)->assertJsonPath('next_step', 'final');

        $third = $this->matchesOf($competition, 'third_place')->sole();
        $final = $this->matchesOf($competition, 'final')->sole();

        $this->assertSame([$semi1->away_team_id, $semi2->home_team_id], [$third->home_team_id, $third->away_team_id]);
        $this->assertSame([$semi1->home_team_id, $semi2->away_team_id], [$final->home_team_id, $final->away_team_id]);
        $this->assertSame($final->match_date->toDateString(), $third->match_date->toDateString());
        $this->assertSame(['16:00', '18:00'], [substr($third->match_time, 0, 5), substr($final->match_time, 0, 5)]);
        $this->assertSame($announced, $final->match_date->toDateString());
        $this->assertSame($announced, $competition->fresh()->end_date->toDateString());

        $this->getJson("/api/v1/competitions/{$competition->id}/knockout", $this->as($this->organizer))->assertOk()
            ->assertJsonPath('knockout.third_place.0.id', $third->id)
            ->assertJsonPath('knockout.final.0.id', $final->id);
    }

    public function test_petite_finale_le_jour_de_match_precedent_si_la_limite_l_impose(): void
    {
        [$third, $final] = $this->lastTwoMatches(['knockout_matches_per_day' => 1]);

        $this->assertTrue($third->match_date->lessThan($final->match_date));
        $this->assertSame(6, $third->match_date->dayOfWeek);
        $this->assertSame(0, $final->match_date->dayOfWeek);
        $this->assertSame($third->match_date->addDay()->toDateString(), $final->match_date->toDateString());
        $this->assertSame(['16:00', '16:00'], [substr($third->match_time, 0, 5), substr($final->match_time, 0, 5)]);
    }

    public function test_tournoi_non_termine_si_la_finale_seule_est_jouee(): void
    {
        [$third, $final] = $this->lastTwoMatches();

        $this->play($final, 2, 0)->assertJsonPath('next_step', null);
        $competition = $final->competition->fresh();
        $this->assertSame('ongoing', $competition->status);
        $this->assertNull($competition->winner_id);
        $this->assertSame(0, AppNotification::where('type', 'competition_finished')->count());

        $this->play($third, 0, 1)->assertJsonPath('next_step', 'finished');
        $competition->refresh();
        $this->assertSame('finished', $competition->status);
        $this->assertSame($final->home_team_id, $competition->winner_id);
        $this->assertSame($third->away_team_id, $competition->third_place_id);
        $this->assertSame(9, AppNotification::where('type', 'competition_finished')->count());
    }

    public function test_tournoi_non_termine_si_la_petite_finale_seule_est_jouee(): void
    {
        [$third, $final] = $this->lastTwoMatches();

        $this->play($third, 1, 0)->assertJsonPath('next_step', null);
        $competition = $final->competition->fresh();
        $this->assertSame('ongoing', $competition->status);
        $this->assertSame(0, AppNotification::where('type', 'competition_finished')->count());

        $this->play($final, 0, 1)->assertJsonPath('next_step', 'finished');
        $competition->refresh();
        $this->assertSame($final->away_team_id, $competition->winner_id);
        $this->assertSame($third->home_team_id, $competition->third_place_id);
        $this->assertSame(9, AppNotification::where('type', 'competition_finished')->count());
    }

    public function test_tirs_au_but_sur_la_petite_finale(): void
    {
        [$third, $final] = $this->lastTwoMatches();

        $this->play($final, 1, 0)->assertJsonPath('next_step', null);
        $this->play($third, 1, 1)->assertJsonPath('next_step', 'awaiting_penalties');
        $this->assertSame('ongoing', $final->competition->fresh()->status);

        $this->postJson("/api/v1/matches/{$third->id}/penalties", ['home_penalty' => 2, 'away_penalty' => 4], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('next_step', 'finished');

        $competition = $final->competition->fresh();
        $this->assertSame('finished', $competition->status);
        $this->assertSame($third->away_team_id, $competition->third_place_id);
        $this->assertSame(9, AppNotification::where('type', 'competition_finished')->count());
    }

    public function test_petite_finale_jouee_finale_en_attente_des_tirs_au_but(): void
    {
        [$third, $final] = $this->lastTwoMatches();

        $this->play($final, 1, 1)->assertJsonPath('next_step', 'awaiting_penalties');
        $this->play($third, 1, 0)->assertJsonPath('next_step', null);
        $this->assertSame('ongoing', $final->competition->fresh()->status);

        $this->postJson("/api/v1/matches/{$final->id}/penalties", ['home_penalty' => 5, 'away_penalty' => 4], $this->as($this->organizer))
            ->assertOk()->assertJsonPath('next_step', 'finished');

        $this->assertSame($final->home_team_id, $final->competition->fresh()->winner_id);
        $this->assertSame(9, AppNotification::where('type', 'competition_finished')->count());
    }

    public function test_troisieme_dans_les_recompenses(): void
    {
        [$third, $final] = $this->lastTwoMatches();
        $this->play($third, 2, 1);
        $this->play($final, 1, 0);

        $team = Team::find($third->home_team_id);
        $this->getJson("/api/v1/competitions/{$final->competition_id}")->assertOk()
            ->assertJsonPath('competition.third_place_id', $team->id)
            ->assertJsonPath('competition.awards.third_place', ['id' => $team->id, 'name' => $team->name, 'logo' => $team->logo]);
    }

    public function test_sans_petite_finale_le_tournoi_se_termine_sur_la_finale(): void
    {
        $competition = $this->launched(8);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));
        $this->matchesOf($competition, 'semi')->each(fn ($m) => $this->play($m, 1, 0));

        $this->assertSame(0, $this->matchesOf($competition, 'third_place')->count());
        $this->play($this->matchesOf($competition, 'final')->sole(), 1, 0)->assertJsonPath('next_step', 'finished');

        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()
            ->assertJsonPath('competition.has_third_place', false)
            ->assertJsonPath('competition.awards.third_place', null);
    }

    public function test_correction_d_une_demie_refusee_une_fois_la_suite_lancee(): void
    {
        [$third] = $this->lastTwoMatches();
        $semi = $this->matchesOf($third->competition, 'semi')->first();

        // Le vainqueur ne change pas : correction acceptée
        $this->event($semi, ['type' => 'goal', 'team_id' => $semi->home_team_id, 'minute' => 79])->assertCreated();
        $this->event($semi, ['type' => 'goal', 'team_id' => $semi->away_team_id, 'minute' => 80])->assertCreated();

        // Égalité : le perdant de la petite finale et le finaliste ne seraient plus les mêmes
        $this->event($semi, ['type' => 'goal', 'team_id' => $semi->away_team_id, 'minute' => 81])->assertStatus(422)
            ->assertJsonPath('message', 'Le tour suivant est déjà programmé avec ce vainqueur.');
    }

    public function test_quatre_equipes_petite_finale_ignoree(): void
    {
        $competition = $this->launched(4, ['has_third_place' => false]);
        $this->matchesOf($competition)->each(fn ($m) => $this->play($m, 1, 0));

        $this->assertSame('finished', $competition->fresh()->status);
        $this->assertSame(0, GameMatch::where('competition_id', $competition->id)->where('round_type', '!=', 'group')->count());
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()->assertJsonPath('competition.awards.third_place', null);
    }

    // ── Statistiques et classement ────────────────────────────

    public function test_total_des_cartons_de_la_competition(): void
    {
        $competition = $this->launched(4);
        $this->getJson("/api/v1/competitions/{$competition->id}/stats")->assertOk()
            ->assertExactJson(['success' => true, 'yellow_cards' => 0, 'red_cards' => 0]);

        [$first, $second] = $this->matchesOf($competition)->all();
        $this->start($first)->assertOk();
        $this->start($second)->assertOk();
        $home = $this->player($first->home_team_id, 'Avant');
        $this->event($first, ['type' => 'yellow_card', 'player_id' => $home->id, 'minute' => 5])->assertCreated();
        $this->event($first, ['type' => 'red_card', 'player_id' => $home->id, 'minute' => 6])->assertCreated();
        $this->event($second, ['type' => 'yellow_card', 'player_id' => $this->player($second->home_team_id, 'Avant')->id, 'minute' => 7])->assertCreated();

        // Les cartons d'une autre compétition ne comptent pas
        $other = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Autre', 'location' => 'Bobo',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 3, 'status' => 'ongoing']);
        $otherMatch = GameMatch::create(['competition_id' => $other->id, 'home_team_id' => $first->home_team_id, 'away_team_id' => $first->away_team_id,
            'match_date' => '2026-11-01', 'week_number' => 1, 'day_of_week' => 0, 'match_time' => '16:00', 'round_type' => 'group', 'status' => 'played']);
        MatchCard::create(['match_id' => $otherMatch->id, 'team_id' => $first->home_team_id, 'player_id' => $home->id, 'card_type' => 'red', 'minute' => 1]);

        $this->getJson("/api/v1/competitions/{$competition->id}/stats")->assertOk()
            ->assertExactJson(['success' => true, 'yellow_cards' => 2, 'red_cards' => 1]);

        $this->getJson('/api/v1/competitions/00000000-0000-0000-0000-000000000000/stats')->assertNotFound()->assertJsonPath('message', 'Compétition introuvable.');
        $this->getJson('/api/v1/competitions/pas-un-uuid/stats')->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_limite_du_classement_des_buteurs(): void
    {
        $competition = $this->launched(4);
        $match = $this->matchesOf($competition)->first();
        $team = Team::find($match->home_team_id);

        // 55 buteurs : le n°1 marque 2 buts, les autres 1
        foreach (range(1, 55) as $i) {
            $player = $team->players()->create(['full_name' => sprintf('Buteur %02d', $i), 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
            MatchGoal::create(['match_id' => $match->id, 'team_id' => $team->id, 'player_id' => $player->id, 'minute' => 10]);
        }
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $team->id, 'player_id' => $player->id, 'minute' => 11]);

        $scorers = fn (string $query = '') => $this->getJson("/api/v1/competitions/{$competition->id}/scorers$query")->assertOk()->json('scorers');

        $this->assertCount(3, $scorers());
        $this->assertCount(5, $scorers('?limit=5'));
        $this->assertCount(1, $scorers('?limit=1'));
        $this->assertCount(50, $scorers('?limit=50'));
        $this->assertCount(50, $scorers('?limit=1000'));
        foreach (['?limit=0', '?limit=-2', '?limit=abc'] as $invalid) {
            $this->assertCount(3, $scorers($invalid), $invalid);
        }

        // La limite s'applique après le classement
        $this->assertSame(['Buteur 55', 'Buteur 01'], array_column(array_column($scorers('?limit=2'), 'player'), 'full_name'));

        $this->getJson('/api/v1/competitions/pas-un-uuid/scorers')->assertNotFound();
    }

    public function test_statistiques_des_joueurs_de_l_equipe(): void
    {
        $competition = $this->launched(4);
        $match = $this->matchesOf($competition)->first();
        $team = Team::find($match->home_team_id);
        $manager = User::find($team->manager_id);
        $forward = $this->player($team->id, 'Avant');
        $midfielder = $this->player($team->id, 'Milieu');
        $goalkeeper = $this->player($team->id, 'Gardien');
        $opponent = $this->player($match->away_team_id, 'Avant');

        // Un autre tournoi de la même équipe compte aussi
        $other = Competition::create(['organizer_id' => $this->organizer->id, 'name' => 'Autre', 'location' => 'Bobo',
            'start_date' => '2026-11-01', 'max_teams' => 8, 'players_per_team' => 3, 'status' => 'ongoing']);
        $otherMatch = GameMatch::create(['competition_id' => $other->id, 'home_team_id' => $team->id, 'away_team_id' => $match->away_team_id,
            'match_date' => '2026-11-01', 'week_number' => 1, 'day_of_week' => 0, 'match_time' => '16:00', 'round_type' => 'group', 'status' => 'played']);

        MatchGoal::create(['match_id' => $match->id, 'team_id' => $team->id, 'player_id' => $forward->id, 'minute' => 10]);
        MatchGoal::create(['match_id' => $otherMatch->id, 'team_id' => $team->id, 'player_id' => $forward->id, 'minute' => 20]);
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $team->id, 'player_id' => $midfielder->id, 'minute' => 30]);
        // Ne comptent pas : contre son camp, but non attribué, but d'un adversaire
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $match->away_team_id, 'player_id' => $midfielder->id, 'own_goal' => true, 'minute' => 40]);
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $team->id, 'minute' => 50]);
        MatchGoal::create(['match_id' => $match->id, 'team_id' => $match->away_team_id, 'player_id' => $opponent->id, 'minute' => 60]);

        MatchCard::create(['match_id' => $match->id, 'team_id' => $team->id, 'player_id' => $forward->id, 'card_type' => 'yellow', 'minute' => 5]);
        MatchCard::create(['match_id' => $otherMatch->id, 'team_id' => $team->id, 'player_id' => $forward->id, 'card_type' => 'yellow', 'minute' => 6]);
        MatchCard::create(['match_id' => $otherMatch->id, 'team_id' => $team->id, 'player_id' => $forward->id, 'card_type' => 'red', 'minute' => 7]);
        MatchCard::create(['match_id' => $match->id, 'team_id' => $match->away_team_id, 'player_id' => $opponent->id, 'card_type' => 'red', 'minute' => 8]);

        // Tous les joueurs de l'équipe, y compris sans statistiques, meilleurs buteurs d'abord
        $response = $this->getJson("/api/v1/teams/{$team->id}/stats", $this->as($manager))->assertOk();
        $this->assertSame([
            'success' => true,
            'players' => [
                ['id' => $forward->id, 'full_name' => $forward->full_name, 'goals' => 2, 'yellow_cards' => 2, 'red_cards' => 1],
                ['id' => $midfielder->id, 'full_name' => $midfielder->full_name, 'goals' => 1, 'yellow_cards' => 0, 'red_cards' => 0],
                ['id' => $goalkeeper->id, 'full_name' => $goalkeeper->full_name, 'goals' => 0, 'yellow_cards' => 0, 'red_cards' => 0],
            ],
        ], $response->json());
    }

    public function test_statistiques_de_l_equipe_reservees_au_capitaine(): void
    {
        $competition = $this->launched(4);
        $match = $this->matchesOf($competition)->first();
        $team = Team::find($match->home_team_id);

        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->getJson("/api/v1/teams/{$team->id}/stats")->assertUnauthorized();

        foreach ([User::find(Team::find($match->away_team_id)->manager_id), $this->organizer] as $stranger) {
            $this->getJson("/api/v1/teams/{$team->id}/stats", $this->as($stranger))->assertForbidden()
                ->assertExactJson(['success' => false, 'code' => 'forbidden', 'message' => 'Action non autorisée.']);
        }

        $this->getJson('/api/v1/teams/00000000-0000-0000-0000-000000000000/stats', $this->as($this->organizer))->assertNotFound()
            ->assertJsonPath('message', 'Équipe introuvable.');
        $this->getJson('/api/v1/teams/pas-un-uuid/stats', $this->as($this->organizer))->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_programme_avec_score_des_matchs(): void
    {
        $competition = $this->launched(4);
        [$played, $ongoing, $scheduled] = $this->matchesOf($competition)->all();
        $this->play($played, 2, 1);
        $this->at('2026-11-01 16:00:00');
        $this->start($ongoing)->assertOk();
        $this->at('2026-11-01 16:22:30');

        \DB::enableQueryLog();
        $response = $this->getJson("/api/v1/competitions/{$competition->id}/matches")->assertOk();
        $queries = count(\DB::getQueryLog());
        \DB::disableQueryLog();

        $matches = collect($response->json('programme'))->flatMap(fn ($week) => collect($week['matches'])->flatten(1))->keyBy('id');
        $this->assertSame(['home' => 2, 'away' => 1], $matches[$played->id]['score']);
        $this->assertNull($matches[$played->id]['penalties']);
        $this->assertNull($matches[$played->id]['current_minute']);
        $this->assertSame(['home' => 0, 'away' => 0], $matches[$ongoing->id]['score']);
        $this->assertSame(23, $matches[$ongoing->id]['current_minute']);
        $this->assertNull($matches[$scheduled->id]['score']);
        $this->assertArrayNotHasKey('goals', $matches[$played->id]);

        // Eager loading : nombre de requêtes fixe, quel que soit le nombre de matchs
        $this->assertLessThanOrEqual(8, $queries);
    }

    public function test_classement_des_buteurs(): void
    {
        $competition = $this->launched(4);
        $this->getJson("/api/v1/competitions/{$competition->id}/scorers")->assertOk()->assertExactJson(['success' => true, 'scorers' => []]);

        $match = $this->matchesOf($competition)->first();
        $striker = $this->player($match->home_team_id, 'Avant');
        $mid = $this->player($match->home_team_id, 'Milieu');
        $rival = $this->player($match->away_team_id, 'Avant');

        $this->start($match)->assertOk();
        foreach ([[$striker, 5], [$striker, 6], [$rival, 7]] as [$p, $minute]) {
            $this->event($match, ['type' => 'goal', 'player_id' => $p->id, 'minute' => $minute])->assertCreated();
        }
        // Contre son camp et but non attribué : absents du classement
        $this->event($match, ['type' => 'goal', 'player_id' => $mid->id, 'own_goal' => true, 'minute' => 8])->assertCreated();
        $this->event($match, ['type' => 'goal', 'team_id' => $match->home_team_id, 'minute' => 9])->assertCreated();

        $response = $this->getJson("/api/v1/competitions/{$competition->id}/scorers")->assertOk();
        $this->assertSame([$striker->id, $rival->id], array_column(array_column($response->json('scorers'), 'player'), 'id'));
        $this->assertSame(['player' => ['id' => $striker->id, 'full_name' => $striker->full_name],
            'team' => ['id' => $match->home_team_id, 'name' => $match->homeTeam->name, 'logo' => null], 'goals' => 2],
            $response->json('scorers.0'));

        $this->getJson('/api/v1/competitions/00000000-0000-0000-0000-000000000000/scorers')
            ->assertNotFound()->assertJsonPath('message', 'Compétition introuvable.');
    }

    public function test_prix_par_defaut_et_designation_par_l_organisateur(): void
    {
        $competition = $this->launched(4);
        $matches = $this->matchesOf($competition);
        $first = $matches->first();
        $striker = $this->player($first->home_team_id, 'Avant');
        $clumsy = $this->player($first->away_team_id, 'Milieu');

        // Match 1 : 2 buts de l'avant, 3 contre son camp d'un adversaire (ne comptent pas pour lui)
        $this->start($first)->assertOk();
        $this->event($first, ['type' => 'goal', 'player_id' => $striker->id, 'minute' => 5])->assertCreated();
        $this->event($first, ['type' => 'goal', 'player_id' => $striker->id, 'minute' => 6])->assertCreated();
        foreach ([7, 8, 9] as $minute) {
            $this->event($first, ['type' => 'goal', 'player_id' => $clumsy->id, 'own_goal' => true, 'minute' => $minute])->assertCreated();
        }
        $this->close($first)->assertOk();

        $this->patchJson("/api/v1/competitions/{$competition->id}/awards", ['best_player_id' => $striker->id], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('message', 'Les prix se désignent une fois le tournoi terminé.');
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()->assertJsonPath('competition.awards', null);

        $matches->slice(1)->each(fn ($m) => $this->play($m, 0, 0));
        $competition->refresh();
        $this->assertSame('finished', $competition->status);
        $this->assertSame($striker->id, $competition->top_scorer_id);

        // Récompenses lisibles dans le détail de la compétition une fois le tournoi terminé
        $this->getJson("/api/v1/competitions/{$competition->id}")->assertOk()
            ->assertJsonPath('competition.awards.winner.id', $competition->winner_id)
            ->assertJsonPath('competition.awards.top_scorer.id', $striker->id)
            ->assertJsonPath('competition.awards.top_scorer.goals', 2)
            ->assertJsonPath('competition.awards.best_goalkeeper.id', $competition->best_goalkeeper_id)
            ->assertJsonPath('competition.awards.best_player.id', $competition->best_player_id);

        // Gardien par défaut : gardien inscrit de l'équipe qui a encaissé le moins (égalité : ordre alphabétique)
        $minConceded = DB::table('group_team')->min('goals_against');
        $expected = DB::table('group_team')->where('goals_against', $minConceded)->pluck('team_id')
            ->map(fn ($team) => $this->player($team, 'Gardien'))
            ->sortBy('full_name')->first();
        $this->assertSame($expected->id, $competition->best_goalkeeper_id);
        $this->assertNotSame($this->player($first->away_team_id, 'Gardien')->id, $competition->best_goalkeeper_id); // 5 buts encaissés

        // Désignation par l'organisateur, avec les identifiants lus dans GET /registrations
        $players = collect($this->getJson("/api/v1/competitions/{$competition->id}/registrations", $this->as($this->organizer))->assertOk()
            ->json('registrations'))->flatMap(fn ($r) => $r['players']);
        $this->assertSame($clumsy->id, $players->firstWhere('full_name', $clumsy->full_name)['id']);
        $goalkeeper = (object) $players->firstWhere('full_name', $this->player($first->away_team_id, 'Gardien')->full_name);
        $this->assertTrue($goalkeeper->is_goalkeeper);
        $this->patchJson("/api/v1/competitions/{$competition->id}/awards", ['best_player_id' => $clumsy->id, 'best_goalkeeper_id' => $goalkeeper->id], $this->as($this->organizer))
            ->assertOk()
            ->assertJsonPath('awards.best_player.id', $clumsy->id)
            ->assertJsonPath('awards.best_goalkeeper.id', $goalkeeper->id)
            ->assertJsonPath('awards.top_scorer.goals', 2);

        $this->patchJson("/api/v1/competitions/{$competition->id}/awards", ['best_goalkeeper_id' => $striker->id], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('message', 'Le meilleur gardien doit être un gardien de but.');
        $outsider = Player::create(['team_id' => $first->home_team_id, 'full_name' => 'Non inscrit', 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
        $this->patchJson("/api/v1/competitions/{$competition->id}/awards", ['best_player_id' => $outsider->id], $this->as($this->organizer))
            ->assertStatus(422)->assertJsonPath('message', 'Le meilleur joueur doit faire partie des joueurs inscrits à ce Maracana.');
        $this->patchJson("/api/v1/competitions/{$competition->id}/awards", ['best_player_id' => $striker->id], $this->as($this->user('x@test.com', 'organizer')))
            ->assertForbidden();
    }

    // ── Matchs du jour ────────────────────────────────────────

    public function test_matchs_du_jour_en_cours_d_abord(): void
    {
        $competition = $this->launched(4);
        $this->at('2026-11-01 17:00:00');
        [$at16, $at18] = $this->matchesOf($competition)->filter(fn ($m) => $m->match_date->toDateString() === '2026-11-01')->values()->all();
        $this->start($at18)->assertOk();

        $response = $this->getJson('/api/v1/organizer/matches/today', $this->as($this->organizer))->assertOk()
            ->assertJsonPath('date', '2026-11-01')
            ->assertJsonCount(2, 'matches')
            ->assertJsonPath('matches.0.id', $at18->id)
            ->assertJsonPath('matches.0.status', 'ongoing')
            ->assertJsonPath('matches.0.started_at', '2026-11-01T17:00:00.000000Z')
            ->assertJsonPath('matches.0.competition', ['id' => $competition->id, 'name' => 'Maracana de Ouaga'])
            ->assertJsonPath('matches.1.id', $at16->id)
            ->assertJsonPath('matches.1.score', ['home' => 0, 'away' => 0]);

        $this->assertSame([], $this->getJson('/api/v1/organizer/matches/today', $this->as($this->user('autre@test.com', 'organizer')))->json('matches'));
    }
}
