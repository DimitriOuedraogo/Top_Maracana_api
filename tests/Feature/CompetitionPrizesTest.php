<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CompetitionPrizesTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizer = User::forceCreate([
            'name'              => 'Organisateur',
            'email'             => 'orga@test.com',
            'password'          => Hash::make('password'),
            'role'              => 'organizer',
            'email_verified_at' => now(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name'             => 'Maracana des tests',
            'location'         => 'Ouagadougou',
            'start_date'       => now()->addDays(5)->toDateString(),
            'end_date'         => now()->addDays(20)->toDateString(),
            'max_teams'        => 4,
            'players_per_team' => 4,
            'matches_per_day'  => 2,
        ], $overrides);
    }

    private function createCompetition(array $overrides = [])
    {
        return $this->actingAs($this->organizer, 'api')
            ->postJson('/api/v1/competitions', $this->payload($overrides));
    }

    public function test_creation_avec_prizes_valides(): void
    {
        $prizes = [
            ['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée + médailles'],
            ['type' => 'rank', 'rank' => 2, 'amount' => 250000, 'item' => null],
            ['type' => 'top_scorer', 'rank' => null, 'amount' => 25000, 'item' => 'Ballon officiel'],
        ];

        $this->createCompetition(['prizes' => $prizes, 'prize_notes' => 'Remise des prix à 20h'])
            ->assertCreated()
            ->assertJsonPath('competition.prizes', $prizes)
            ->assertJsonPath('competition.prize_notes', 'Remise des prix à 20h');
    }

    public function test_prix_sans_montant_ni_lot_refuse(): void
    {
        $this->createCompetition(['prizes' => [['type' => 'rank', 'rank' => 1, 'amount' => null, 'item' => '  ']]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prizes.0' => 'doit avoir un montant ou un lot']);
    }

    public function test_deux_prix_rang_1_refuses(): void
    {
        $this->createCompetition(['prizes' => [
            ['type' => 'rank', 'rank' => 1, 'amount' => 1000],
            ['type' => 'rank', 'rank' => 1, 'amount' => 500],
        ]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prizes.1' => 'Le rang 1 est attribué plusieurs fois.']);
    }

    public function test_deux_meilleurs_buteurs_refuses(): void
    {
        $this->createCompetition(['prizes' => [
            ['type' => 'top_scorer', 'amount' => 1000],
            ['type' => 'top_scorer', 'item' => 'Ballon'],
        ]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prizes.1' => 'une seule récompense « Meilleur buteur »']);
    }

    public function test_rang_4_refuse(): void
    {
        $this->createCompetition(['prizes' => [['type' => 'rank', 'rank' => 4, 'amount' => 1000]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prizes.0.rank' => 'Le rang doit être 1, 2 ou 3.']);
    }

    public function test_rang_obligatoire_et_reserve_au_classement(): void
    {
        $this->createCompetition(['prizes' => [
            ['type' => 'rank', 'amount' => 1000],
            ['type' => 'best_player', 'rank' => 1, 'amount' => 1000],
        ]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['prizes.0.rank', 'prizes.1.rank']);
    }

    public function test_creation_ancien_format_prize_description(): void
    {
        $this->createCompetition(['prize_description' => '1er: 500 000 FCFA + Trophée | 2e: 250 000 FCFA | Venez nombreux'])
            ->assertCreated()
            ->assertJsonPath('competition.prizes', [
                ['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée'],
                ['type' => 'rank', 'rank' => 2, 'amount' => 250000, 'item' => null],
            ])
            ->assertJsonPath('competition.prize_notes', 'Venez nombreux');
    }

    public function test_prize_notes_avec_deux_points_et_barre_conserve_intact(): void
    {
        $notes = 'Trophée : offert par la mairie | buvette sur place';

        $response = $this->createCompetition(['prize_notes' => $notes])
            ->assertCreated()
            ->assertJsonPath('competition.prize_notes', $notes);

        $this->assertSame($notes, Competition::find($response->json('competition.id'))->prize_notes);
    }

    public function test_prize_description_generee_dans_la_reponse(): void
    {
        $response = $this->createCompetition([
            'prizes' => [
                ['type' => 'best_goalkeeper', 'amount' => 10000],
                ['type' => 'rank', 'rank' => 1, 'amount' => 500000, 'item' => 'Trophée'],
            ],
            'prize_notes' => 'Offert par : la mairie',
        ])->assertCreated();

        $expected = '1er: 500 000 FCFA + Trophée | Meilleur gardien — 10 000 FCFA | Offert par - la mairie';

        $response->assertJsonPath('competition.prize_description', $expected);
        // Colonne legacy synchronisée en base (utile en cas de retour arrière du backend)
        $this->assertSame($expected, DB::table('competitions')->value('prize_description'));
        $this->getJson('/api/v1/competitions/' . $response->json('competition.id'))
            ->assertOk()
            ->assertJsonPath('competition.prize_description', $expected);
    }

    public function test_competition_sans_prix_renvoie_tableau_vide(): void
    {
        $id = $this->createCompetition()->assertCreated()->json('competition.id');

        $this->getJson("/api/v1/competitions/$id")
            ->assertOk()
            ->assertJsonPath('competition.prizes', [])
            ->assertJsonPath('competition.prize_notes', null)
            ->assertJsonPath('competition.prize_description', null);
    }

    public function test_modification_ancien_format_remplace_les_prix(): void
    {
        $id = $this->createCompetition([
            'prizes' => [['type' => 'rank', 'rank' => 1, 'amount' => 1000, 'item' => null]],
        ])->json('competition.id');

        $this->actingAs($this->organizer, 'api')
            ->postJson("/api/v1/competitions/$id", [
                'matches_per_day'   => 2,
                'prize_description' => '1er: 200 000 FCFA | Meilleur buteur — Ballon',
            ])
            ->assertOk()
            ->assertJsonPath('competition.prizes', [
                ['type' => 'rank', 'rank' => 1, 'amount' => 200000, 'item' => null],
                ['type' => 'top_scorer', 'rank' => null, 'amount' => null, 'item' => 'Ballon'],
            ]);
    }
}
