<?php

namespace Tests\Feature;

use App\Models\Competition;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** dev:fill-competition : remplit un Maracana par le vrai parcours, sans push ni SMS */
class FillCompetitionCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_remplit_le_maracana_le_lance_et_demarre_un_match(): void
    {
        Http::preventStrayRequests();
        $organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer', 'fcm_token' => 'jeton-orga']);
        $competition = Competition::create(['organizer_id' => $organizer->id, 'name' => 'Espoir Maracana', 'location' => 'Ouaga',
            'start_date' => now()->addDays(10)->toDateString(), 'max_teams' => 4, 'players_per_team' => 2, 'matches_per_day' => 2, 'status' => 'registration_open']);
        $competition->days()->create(['day_of_week' => 6]);
        $competition->timeSlots()->create(['start_time' => '16:00', 'end_time' => '17:30']);
        $competition->timeSlots()->create(['start_time' => '18:00', 'end_time' => '19:30']);

        foreach (range(1, 5) as $i) {
            $manager = User::forceCreate(['name' => "Capitaine $i", 'phone' => '+2267000010' . $i, 'role' => 'team_manager', 'fcm_token' => "jeton-$i"]);
            $team = Team::create(['manager_id' => $manager->id, 'name' => "Équipe $i"]);
            Player::create(['team_id' => $team->id, 'full_name' => "Gardien $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => true]);
            Player::create(['team_id' => $team->id, 'full_name' => "Joueur $i", 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
        }
        // Sans gardien : ignorée
        $noKeeper = Team::create(['manager_id' => User::forceCreate(['name' => 'Sans gardien', 'phone' => '+22670000199', 'role' => 'team_manager'])->id, 'name' => 'Sans gardien']);
        Player::create(['team_id' => $noKeeper->id, 'full_name' => 'A', 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);
        Player::create(['team_id' => $noKeeper->id, 'full_name' => 'B', 'birth_date' => '2000-01-01', 'is_goalkeeper' => false]);

        $this->artisan('dev:fill-competition', ['competition' => 'Espoir', '--start' => true])->assertSuccessful();

        $competition->refresh();
        $this->assertSame('ongoing', $competition->status);
        $this->assertSame(4, $competition->registrations()->where('status', 'approved')->count());
        $this->assertFalse($competition->registrations()->where('team_id', $noKeeper->id)->exists());
        $this->assertGreaterThan(0, $competition->matches()->count());
        $this->assertSame(1, $competition->matches()->where('status', 'ongoing')->count());
    }

    public function test_refuse_un_maracana_qui_n_est_pas_en_inscription(): void
    {
        $organizer = User::forceCreate(['name' => 'Orga', 'phone' => '+22670000001', 'role' => 'organizer']);
        Competition::create(['organizer_id' => $organizer->id, 'name' => 'Fini', 'location' => 'Ouaga', 'start_date' => '2026-01-01',
            'max_teams' => 4, 'players_per_team' => 2, 'status' => 'finished']);

        $this->artisan('dev:fill-competition', ['competition' => 'Fini'])->assertFailed();
    }
}
