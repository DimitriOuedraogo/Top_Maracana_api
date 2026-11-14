<?php

namespace Database\Seeders;

use App\Models\Competition;
use App\Models\Player;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\Scheduling\CompetitionScheduler;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class MaracanaTestSeeder extends Seeder
{
    public function run(): void
    {
        // ── 1. ORGANISATEUR ───────────────────────────────────────
        $organizer = User::forceCreate([
            'name'              => 'Organisateur Test',
            'email'             => 'organisateur@test.com',
            'phone'             => '+22670000001',
            'phone_verified_at' => Carbon::now(),
            'pin_hash'          => Hash::make('2580'),
            'role'              => 'organizer',
            'email_verified_at' => Carbon::now(),
        ]);

        // ── 2. COMPÉTITION ────────────────────────────────────────
        $competition = Competition::create([
            'organizer_id'     => $organizer->id,
            'name'             => 'Maracana Test Cup',
            'location'         => 'Stade Municipal de Ouagadougou',
            'max_teams'        => 4,
            'players_per_team' => 4,
            'registration_fee' => 0,
            'age_min'          => 16,
            'age_max'          => 45,
            'status'           => 'registration_open',
            'start_date'       => Carbon::now()->addDays(10)->format('Y-m-d'),
        ]);

        // Jours (samedi, dimanche) et créneaux : indispensables pour générer le programme
        $competition->days()->create(['day_of_week' => 6]);
        $competition->days()->create(['day_of_week' => 0]);
        $competition->timeSlots()->create(['start_time' => '16:00', 'end_time' => '17:30']);
        $competition->timeSlots()->create(['start_time' => '18:00', 'end_time' => '19:30']);

        // Date de fin estimée à partir du calendrier simulé
        app(CompetitionScheduler::class)->refreshEndDate($competition);

        // ── 3. ÉQUIPES + JOUEURS ──────────────────────────────────
        $teamsData = [
            ['name' => 'Les Étalons FC',   'manager_name' => 'Kaboré Issouf',    'email' => 'kabore@test.com',    'phone' => '+22670000002'],
            ['name' => 'Stallions United', 'manager_name' => 'Traoré Moussa',    'email' => 'traore@test.com',    'phone' => '+22670000003'],
            ['name' => 'Black Stars BF',   'manager_name' => 'Sawadogo Abdoul',  'email' => 'sawadogo@test.com',  'phone' => '+22670000004'],
            ['name' => 'Faso Warriors',    'manager_name' => 'Ouédraogo Lamine', 'email' => 'ouedraogo@test.com', 'phone' => '+22670000005'],
            ['name' => 'Desert Lions',     'manager_name' => 'Zongo Issa',       'email' => 'zongo@test.com',     'phone' => '+22670000006'],
        ];

        $teams = [];

        foreach ($teamsData as $i => $data) {
            $num = $i + 1;

            $manager = User::forceCreate([
                'name'              => $data['manager_name'],
                'email'             => $data['email'],
                'phone'             => $data['phone'],
                'phone_verified_at' => Carbon::now(),
                'pin_hash'          => Hash::make('2580'),
                'role'              => 'team_manager',
                'email_verified_at' => Carbon::now(),
            ]);

            $team = Team::create([
                'manager_id' => $manager->id,
                'name'       => $data['name'],
                'logo'       => null,
            ]);

            // 1 gardien + 3 joueurs de champ
            $playersData = [
                ['full_name' => "Gardien {$num}",  'is_goalkeeper' => true,  'birth_date' => '2000-01-15'],
                ['full_name' => "Joueur {$num}A",  'is_goalkeeper' => false, 'birth_date' => '1998-03-20'],
                ['full_name' => "Joueur {$num}B",  'is_goalkeeper' => false, 'birth_date' => '2001-07-10'],
                ['full_name' => "Joueur {$num}C",  'is_goalkeeper' => false, 'birth_date' => '1999-11-05'],
            ];

            foreach ($playersData as $playerData) {
                Player::create([
                    'team_id'       => $team->id,
                    'full_name'     => $playerData['full_name'],
                    'is_goalkeeper' => $playerData['is_goalkeeper'],
                    'birth_date'    => $playerData['birth_date'],
                ]);
            }

            $teams[] = ['team' => $team, 'manager' => $manager];
        }

        // ── 4. INSCRIPTIONS (3 premières équipes inscrites) ───────
        // Les 2 premières approuvées, la 3ème en attente
        $statuses = ['approved', 'approved', 'pending'];

        foreach (array_slice($teams, 0, 3) as $i => $entry) {
            $team    = $entry['team'];
            $players = $team->players;

            $registration = Registration::create([
                'competition_id' => $competition->id,
                'team_id'        => $team->id,
                'status'         => $statuses[$i],
            ]);

            // Attacher les 4 joueurs à l'inscription
            $registration->players()->attach($players->pluck('id')->toArray());
        }

        $this->command->info('✅ Données de test créées :');
        $this->command->info("   • 1 organisateur  → organisateur@test.com / code secret 2580 (capitaines : 2580 aussi)");
        $this->command->info("   • 1 compétition   → Maracana Test Cup (max 4 équipes, 4 joueurs/équipe)");
        $this->command->info("   • 5 équipes de 4 joueurs (1 gardien + 3 de champ)");
        $this->command->info("   • 2 inscriptions approuvées, 1 en attente, 2 équipes non inscrites");
    }
}
