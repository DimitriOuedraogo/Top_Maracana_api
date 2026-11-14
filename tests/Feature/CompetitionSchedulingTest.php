<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchGoal;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CompetitionSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelToDate('2026-10-17 10:00:00');

        $this->organizer = User::forceCreate([
            'name'              => 'Organisateur',
            'email'             => 'orga@test.com',
            'password'          => Hash::make('password'),
            'role'              => 'organizer',
            'email_verified_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function travelToDate(string $date): void
    {
        Carbon::setTestNow($date);
        CarbonImmutable::setTestNow($date);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name'             => 'Maracana de Ouaga',
            'location'         => 'Stade municipal',
            'start_date'       => '2026-11-01',
            'max_teams'        => 8,
            'players_per_team' => 4,
            'matches_per_day'  => 2,
            'days'             => [6, 0],
            'time_slots'       => [
                ['start_time' => '16:00', 'end_time' => '17:30'],
                ['start_time' => '18:00', 'end_time' => '19:30'],
            ],
        ], $overrides);
    }

    private function createCompetition(array $overrides = []): string
    {
        return $this->actingAs($this->organizer, 'api')
            ->postJson('/api/v1/competitions', $this->payload($overrides))
            ->assertCreated()
            ->json('competition.id');
    }

    /** Inscrit et approuve $count équipes (chacune avec un gardien et un joueur de champ). */
    private function registerAndApprove(string $competitionId, int $count, int $offset = 0): void
    {
        for ($i = $offset + 1; $i <= $offset + $count; $i++) {
            $manager = User::forceCreate([
                'name' => "Manager $i", 'email' => "manager$i@test.com",
                'password' => Hash::make('password'), 'role' => 'team_manager',
            ]);
            $team = Team::create(['manager_id' => $manager->id, 'name' => "Équipe $i"]);
            Player::create(['team_id' => $team->id, 'full_name' => "Gardien $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);
            Player::create(['team_id' => $team->id, 'full_name' => "Joueur $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
            $registration = Registration::create(['competition_id' => $competitionId, 'team_id' => $team->id, 'status' => 'pending']);
            $registration->players()->attach($team->players()->pluck('id')); // sélection pour ce Maracana

            $this->actingAs($this->organizer, 'api')
                ->patchJson("/api/v1/registrations/{$registration->id}/approve")
                ->assertOk();
        }
    }

    /** Clôture les matchs dans l'ordre du calendrier, l'équipe à domicile gagnant 1-0. */
    private function closeMatches($matches): void
    {
        foreach ($matches->sortBy(fn ($m) => $m->match_date->toDateString() . $m->match_time) as $match) {
            $this->goals($match, 1, 0);
            $this->actingAs($this->organizer, 'api')->postJson("/api/v1/matches/{$match->id}/close")->assertOk();
        }
    }

    /** Le score se calcule à partir des buts : buts non attribués pour chaque équipe */
    private function goals(GameMatch $match, int $home, int $away): void
    {
        foreach ([[$match->home_team_id, $home], [$match->away_team_id, $away]] as [$teamId, $count]) {
            for ($i = 0; $i < $count; $i++) {
                MatchGoal::create(['match_id' => $match->id, 'team_id' => $teamId, 'player_id' => null, 'minute' => 10 + $i]);
            }
        }
    }

    private function referenceCase(string $name): array
    {
        $cases = json_decode(file_get_contents(base_path('tests/Fixtures/schedule-cases.json')), true)['cases'];

        return collect($cases)->firstWhere('name', $name)['expected'];
    }

    public function test_creation_calcule_la_date_de_fin_et_ignore_celle_envoyee(): void
    {
        $this->actingAs($this->organizer, 'api')
            ->postJson('/api/v1/competitions', $this->payload(['end_date' => '2027-06-30']))
            ->assertCreated()
            ->assertJsonPath('competition.end_date', fn ($date) => str_starts_with($date, '2026-12-05'));
    }

    public function test_validation_du_format(): void
    {
        $this->actingAs($this->organizer, 'api')
            ->postJson('/api/v1/competitions', $this->payload(['max_teams' => 6]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['max_teams' => 'Le nombre d\'équipes doit être 4, 8, 16 ou 32.']);

        $this->postJson('/api/v1/competitions', $this->payload(['matches_per_day' => 7]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['matches_per_day' => 'entre 1 et 6']);

        $this->postJson('/api/v1/competitions', $this->payload([
            'matches_per_day' => 3,
            'time_slots'      => [['start_time' => '16:00', 'end_time' => '17:30']],
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['time_slots' => 'au moins un créneau horaire par match du jour']);
    }

    public function test_maracana_complet_genere_les_matchs_aux_dates_estimees(): void
    {
        $id = $this->createCompetition();
        $this->registerAndApprove($id, 8);

        $competition = Competition::find($id);
        $this->assertSame('ongoing', $competition->status);
        $this->assertSame('2026-12-05', $competition->end_date->toDateString());

        // Mêmes dates et heures que la simulation de référence (seules les équipes diffèrent)
        $expected = collect($this->referenceCase('8 équipes, samedi + dimanche, 2 matchs/jour')['placements'])
            ->where('phase', 'group')
            ->map(fn ($p) => $p['date'] . ' ' . $p['time'])
            ->values()->all();

        $actual = GameMatch::where('competition_id', $id)->orderBy('match_date')->orderBy('match_time')->get()
            ->map(fn ($m) => $m->match_date->toDateString() . ' ' . substr($m->match_time, 0, 5))
            ->all();

        $this->assertSame($expected, $actual);

        $this->getJson("/api/v1/competitions/$id/matches")
            ->assertOk()
            ->assertJsonPath('programme.1.matches.0.0.match_date', '2026-11-01');
    }

    public function test_maracana_complet_en_retard_decale_le_calendrier(): void
    {
        $id = $this->createCompetition();
        $this->registerAndApprove($id, 7);

        // La 8e équipe est approuvée le 3 novembre, après la date de début (1er novembre)
        $this->travelToDate('2026-11-03 09:00:00');
        $this->registerAndApprove($id, 1, offset: 7);

        $this->assertSame('2026-11-07', GameMatch::where('competition_id', $id)->min('match_date'));
        $this->assertSame('2026-11-07', Competition::find($id)->start_date->toDateString());
    }

    public function test_un_seul_groupe_le_premier_gagne_sans_phase_finale(): void
    {
        $id = $this->createCompetition(['max_teams' => 4]);
        $this->registerAndApprove($id, 4);

        $this->actingAs($this->organizer, 'api')
            ->postJson("/api/v1/competitions/$id/generate-knockout")
            ->assertStatus(400);

        $this->closeMatches(GameMatch::where('competition_id', $id)->get());

        $leader = DB::table('group_team')->orderByDesc('points')->orderByDesc('goal_difference')->value('team_id');
        $competition = Competition::find($id);

        $this->assertSame('finished', $competition->status);
        $this->assertSame($leader, $competition->winner_id);
    }

    public function test_limite_phase_finale_en_creation_lecture_et_validation(): void
    {
        $id = $this->createCompetition(['knockout_matches_per_day' => 1]);
        $this->getJson("/api/v1/competitions/$id")->assertOk()->assertJsonPath('competition.knockout_matches_per_day', 1);

        // Multipart : tout arrive en texte, et un champ vide vaut null
        $this->actingAs($this->organizer, 'api')->post("/api/v1/competitions/$id", $this->payload(['knockout_matches_per_day' => '2']), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('competition.knockout_matches_per_day', 2);
        $this->actingAs($this->organizer, 'api')->post("/api/v1/competitions/$id", $this->payload(['knockout_matches_per_day' => '']), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('competition.knockout_matches_per_day', null);

        foreach ([0, 3, 'abc'] as $invalid) {
            $this->actingAs($this->organizer, 'api')
                ->postJson('/api/v1/competitions', $this->payload(['knockout_matches_per_day' => $invalid]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('knockout_matches_per_day');
        }

        // Ancienne app : champ absent, la valeur enregistrée est gardée
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['knockout_matches_per_day' => 2, 'matches_per_day' => 2])->assertOk();
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'name' => 'Autre nom'])
            ->assertOk()->assertJsonPath('competition.knockout_matches_per_day', 2);

        // matches_per_day baissé sous la limite : pas d'erreur, la limite est plafonnée au calcul
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 1])->assertOk();
    }

    public function test_limite_phase_finale_change_la_date_de_fin_avant_le_lancement(): void
    {
        $limited = '8 équipes, samedi seul, 2 matchs/jour, phase finale 1 match/jour';
        $fallback = '8 équipes, samedi seul, 2 matchs/jour, phase finale null (repli)';
        $overrides = ['start_date' => '2026-11-07', 'days' => [6]];
        $id = $this->createCompetition($overrides);

        $this->assertSame($this->referenceCase($fallback)['end_date'], Competition::find($id)->end_date->toDateString());

        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'knockout_matches_per_day' => 1])->assertOk();
        $this->assertSame($this->referenceCase($limited)['end_date'], Competition::find($id)->end_date->toDateString());
        $this->assertNotSame($this->referenceCase($fallback)['end_date'], $this->referenceCase($limited)['end_date']);
    }

    public function test_repli_sur_matches_per_day_quand_la_limite_est_null(): void
    {
        $id = $this->createCompetition(['start_date' => '2026-11-07', 'days' => [6]]);
        $this->registerAndApprove($id, 8);
        $this->closeMatches(GameMatch::where('competition_id', $id)->where('round_type', 'group')->get());

        $expected = collect($this->referenceCase('8 équipes, samedi seul, 2 matchs/jour, phase finale null (repli)')['placements'])->where('phase', 'semi');
        $semis = GameMatch::where('competition_id', $id)->where('round_type', 'semi')->orderBy('match_time')->get();

        $this->assertSame($expected->pluck('date')->all(), $semis->map(fn ($m) => $m->match_date->toDateString())->all());
        $this->assertSame($expected->pluck('time')->all(), $semis->map(fn ($m) => substr($m->match_time, 0, 5))->all());
        $this->assertCount(1, array_unique($expected->pluck('date')->all()));
    }

    public function test_vraie_phase_finale_respecte_la_limite(): void
    {
        $id = $this->createCompetition(['start_date' => '2026-11-07', 'days' => [6], 'knockout_matches_per_day' => 1]);
        $this->registerAndApprove($id, 8);
        $end = Competition::find($id)->end_date->toDateString();

        $this->closeMatches(GameMatch::where('competition_id', $id)->where('round_type', 'group')->get());

        $expected = $this->referenceCase('8 équipes, samedi seul, 2 matchs/jour, phase finale 1 match/jour');
        $semis = GameMatch::where('competition_id', $id)->where('round_type', 'semi')->orderBy('match_date')->get();

        $this->assertSame(
            collect($expected['placements'])->where('phase', 'semi')->pluck('date')->all(),
            $semis->map(fn ($m) => $m->match_date->toDateString())->all()
        );
        $this->assertSame(['16:00', '16:00'], $semis->map(fn ($m) => substr($m->match_time, 0, 5))->all());
        $this->assertSame($expected['end_date'], $end);
        $this->assertSame($end, Competition::find($id)->end_date->toDateString());
    }

    public function test_limite_phase_finale_verrouillee_des_le_lancement(): void
    {
        $id = $this->createCompetition(['knockout_matches_per_day' => 1]);
        $this->registerAndApprove($id, 8);
        $this->assertSame('ongoing', Competition::find($id)->status);
        $end = Competition::find($id)->end_date->toDateString();

        foreach ([2, null] as $changed) {
            $this->actingAs($this->organizer, 'api')
                ->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'knockout_matches_per_day' => $changed])
                ->assertStatus(422)
                ->assertExactJson([
                    'success' => false,
                    'code'    => 'settings_locked',
                    'message' => 'Le tournoi est lancé : les réglages de la phase finale ne peuvent plus être modifiés.',
                ]);
        }

        // Même valeur, y compris en texte (multipart), ou champ absent : pas une erreur
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'knockout_matches_per_day' => 1])->assertOk();
        $this->actingAs($this->organizer, 'api')->post("/api/v1/competitions/$id", ['matches_per_day' => '2', 'knockout_matches_per_day' => '1'], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'name' => 'Autre nom'])->assertOk();

        $this->assertSame(1, Competition::find($id)->knockout_matches_per_day);
        $this->assertSame($end, Competition::find($id)->end_date->toDateString());

        // Tournoi terminé : toujours verrouillé
        Competition::find($id)->update(['status' => 'finished']);
        $this->actingAs($this->organizer, 'api')
            ->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'knockout_matches_per_day' => 2])
            ->assertStatus(422)->assertJsonPath('code', 'settings_locked');
    }

    public function test_petite_finale_en_creation_lecture_et_multipart(): void
    {
        $id = $this->createCompetition();
        $this->getJson("/api/v1/competitions/$id")->assertOk()->assertJsonPath('competition.has_third_place', false);

        // Multipart : tout arrive en texte
        foreach ([['true', true], ['false', false], ['1', true], ['0', false]] as [$sent, $expected]) {
            $this->actingAs($this->organizer, 'api')->post("/api/v1/competitions/$id", $this->payload(['has_third_place' => $sent]), ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('competition.has_third_place', $expected);
        }
        $this->actingAs($this->organizer, 'api')->post('/api/v1/competitions', $this->payload(['has_third_place' => 'true']), ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('competition.has_third_place', true);

        $this->actingAs($this->organizer, 'api')->postJson('/api/v1/competitions', $this->payload(['has_third_place' => 'peut-etre']))
            ->assertStatus(422)->assertJsonValidationErrors('has_third_place');
    }

    public function test_petite_finale_recalcule_la_date_de_fin_avant_le_lancement(): void
    {
        $id = $this->createCompetition(['start_date' => '2026-11-07', 'days' => [6], 'knockout_matches_per_day' => 1]);
        $without = Competition::find($id)->end_date->toDateString();

        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'has_third_place' => true])->assertOk();

        $expected = $this->referenceCase('8 équipes, samedi seul, phase finale 1 match/jour, petite finale le samedi précédent');
        $this->assertSame($expected['end_date'], Competition::find($id)->end_date->toDateString());
        $this->assertNotSame($without, $expected['end_date']);
        $this->assertSame(16, $expected['total_matches']);
    }

    public function test_petite_finale_verrouillee_des_le_lancement(): void
    {
        $id = $this->createCompetition(['has_third_place' => true]);
        $this->registerAndApprove($id, 8);

        foreach ([false, 'false', '0'] as $changed) {
            $this->actingAs($this->organizer, 'api')
                ->post("/api/v1/competitions/$id", ['matches_per_day' => '2', 'has_third_place' => $changed], ['Accept' => 'application/json'])
                ->assertStatus(422)->assertJsonPath('code', 'settings_locked');
        }

        foreach ([true, 'true', '1'] as $same) {
            $this->actingAs($this->organizer, 'api')
                ->post("/api/v1/competitions/$id", ['matches_per_day' => '2', 'has_third_place' => $same], ['Accept' => 'application/json'])
                ->assertOk();
        }

        $this->assertTrue(Competition::find($id)->has_third_place);
    }

    public function test_quatre_equipes_petite_finale_ignoree_a_la_creation(): void
    {
        $id = $this->createCompetition(['max_teams' => 4, 'has_third_place' => true]);

        $this->assertFalse(Competition::find($id)->has_third_place);
        $this->assertSame(
            $this->referenceCase('4 équipes, samedi + dimanche, petite finale ignorée')['end_date'],
            Competition::find($id)->end_date->toDateString()
        );

        $other = $this->createCompetition(['has_third_place' => true]);
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$other", ['matches_per_day' => 2, 'max_teams' => 4])->assertOk();
        $this->assertFalse(Competition::find($other)->has_third_place);
    }

    public function test_quatre_equipes_limite_phase_finale_ignoree(): void
    {
        $id = $this->createCompetition(['max_teams' => 4, 'knockout_matches_per_day' => 99]);
        $this->assertNull(Competition::find($id)->knockout_matches_per_day);

        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$id", ['matches_per_day' => 2, 'knockout_matches_per_day' => 1])
            ->assertOk()->assertJsonPath('competition.knockout_matches_per_day', null);

        // Passage de 8 à 4 équipes : le réglage est effacé
        $other = $this->createCompetition(['knockout_matches_per_day' => 1]);
        $this->actingAs($this->organizer, 'api')->postJson("/api/v1/competitions/$other", ['matches_per_day' => 2, 'max_teams' => 4])->assertOk();
        $this->assertNull(Competition::find($other)->knockout_matches_per_day);
    }

    public function test_phase_finale_enchainee_automatiquement_jusqua_la_finale(): void
    {
        $id = $this->createCompetition();
        $this->registerAndApprove($id, 8);

        // Aucun appel manuel : chaque tour est créé à la clôture du dernier match du tour précédent
        $this->closeMatches(GameMatch::where('competition_id', $id)->where('round_type', 'group')->get());

        // Demies : au plus tôt 2 jours après le dernier match de groupe (samedi 21) → samedi 28
        $semis = GameMatch::where('competition_id', $id)->where('round_type', 'semi')->get();
        $this->assertCount(2, $semis);
        $this->assertSame(['2026-11-28'], $semis->map(fn ($m) => $m->match_date->toDateString())->unique()->values()->all());
        $this->assertSame('2026-12-05', Competition::find($id)->end_date->toDateString());
        $this->assertFalse(GameMatch::where('competition_id', $id)->where('round_type', 'final')->exists());

        $this->closeMatches($semis);

        $final = GameMatch::where('competition_id', $id)->where('round_type', 'final')->firstOrFail();
        $this->assertSame('2026-12-05', $final->match_date->toDateString());

        $this->closeMatches(collect([$final]));

        $competition = Competition::find($id);
        $this->assertSame('finished', $competition->status);
        $this->assertSame($final->home_team_id, $competition->winner_id);
        $this->assertNotNull($competition->best_goalkeeper_id);

        // Statistiques de la compétition (passaient par teams.competition_id, colonne supprimée)
        $this->getJson("/api/v1/competitions/$id/statistics")
            ->assertOk()
            ->assertJsonPath('best_goalkeeper.goals_against', fn ($n) => is_numeric($n))
            ->assertJsonPath('best_player.team', fn ($name) => str_starts_with($name, 'Équipe'));

        // Les endpoints manuels restent disponibles mais n'ont plus rien à générer
        $this->actingAs($this->organizer, 'api')
            ->postJson("/api/v1/competitions/$id/generate-knockout")
            ->assertStatus(400);
    }

    public function test_match_nul_en_phase_finale_attend_les_tirs_au_but(): void
    {
        $id = $this->createCompetition();
        $this->registerAndApprove($id, 8);
        $this->closeMatches(GameMatch::where('competition_id', $id)->where('round_type', 'group')->get());

        [$semi1, $semi2] = GameMatch::where('competition_id', $id)->where('round_type', 'semi')
            ->orderBy('match_date')->orderBy('match_time')->get()->all();

        // Demi 1 gagnée normalement, demi 2 nulle (2-2)
        $this->closeMatches(collect([$semi1]));
        $this->goals($semi2, 2, 2);
        $this->actingAs($this->organizer, 'api')
            ->postJson("/api/v1/matches/{$semi2->id}/close")
            ->assertOk()
            ->assertJsonPath('next_step', 'awaiting_penalties');

        $this->assertFalse(GameMatch::where('competition_id', $id)->where('round_type', 'final')->exists());

        // Les tirs au but désignent le qualifié (l'équipe à l'extérieur) → la finale est créée
        $this->postJson("/api/v1/matches/{$semi2->id}/penalties", ['home_penalty' => 3, 'away_penalty' => 4])
            ->assertOk()
            ->assertJsonPath('next_step', 'final');

        $final = GameMatch::where('competition_id', $id)->where('round_type', 'final')->firstOrFail();
        $this->assertSame($semi1->home_team_id, $final->home_team_id);
        $this->assertSame($semi2->away_team_id, $final->away_team_id);

        // Finale nulle aussi : la compétition ne se termine qu'après les tirs au but
        // Finale 0-0 : aucun but
        $this->postJson("/api/v1/matches/{$final->id}/close")->assertJsonPath('next_step', 'awaiting_penalties');
        $this->assertSame('ongoing', Competition::find($id)->status);

        $this->postJson("/api/v1/matches/{$final->id}/penalties", ['home_penalty' => 5, 'away_penalty' => 4])
            ->assertJsonPath('next_step', 'finished');

        $competition = Competition::find($id);
        $this->assertSame('finished', $competition->status);
        $this->assertSame($final->home_team_id, $competition->winner_id);

        // Saisie invalide → 422 (et non 500)
        $this->postJson("/api/v1/matches/{$final->id}/penalties", ['home_penalty' => -1, 'away_penalty' => 2])
            ->assertStatus(422);
    }
}
