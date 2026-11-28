<?php

namespace App\Console\Commands;

use App\Models\Competition;
use App\Models\Registration;
use App\Models\Team;
use App\Models\User;
use App\Services\FcmService;
use App\Services\MatchCenterService;
use App\Services\RegistrationService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * DÉVELOPPEMENT : remplit un Maracana avec des équipes de test, par le vrai parcours de l'app
 * (inscription par le capitaine, validation par l'organisateur). À la dernière validation, l'API
 * génère groupes et calendrier et le Maracana passe « en cours ».
 * Aucun push Firebase ni SMS n'est envoyé ; les notifications dans l'app sont créées normalement.
 */
class FillCompetition extends Command
{
    protected $signature = 'dev:fill-competition
        {competition : nom (ou début du nom) ou identifiant du Maracana}
        {--start : démarre aussi le premier match, version 2 de l'app, avec ADMIN_LIVE_MODE=true}';

    protected $description = 'DÉVELOPPEMENT : inscrit et valide des équipes de test jusqu\'à remplir un Maracana';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Commande interdite en production.');
            return self::FAILURE;
        }

        // Rien ne sort de la machine : pas de push, pas de SMS, la file d'attente tourne ici même
        app()->instance(FcmService::class, new class extends FcmService {
            public function __construct() {}
            public function send(string $fcmToken, string $title, string $body, array $data = []): void {}
        });
        config([
            'queue.default' => 'sync',
            'sms.driver' => 'log',
            'sms.notifications' => ['convocation' => false, 'reminder' => false, 'result' => false],
        ]);
        $registrations = app(RegistrationService::class); // reconstruit avec le faux FcmService

        $competition = $this->findCompetition((string) $this->argument('competition'));
        if (!$competition) {
            return self::FAILURE;
        }
        if ($competition->status !== 'registration_open') {
            $this->error("« {$competition->name} » n'est pas en inscription (statut : {$competition->status}).");
            return self::FAILURE;
        }

        $organizer = $competition->organizer;
        $missing = $competition->max_teams - $competition->registrations()->where('status', 'approved')->count();
        $this->info("« {$competition->name} » : {$missing} équipe(s) à ajouter.");

        // D'abord les inscriptions déjà en attente, puis de nouvelles équipes
        $pending = $competition->registrations()->where('status', 'pending')->orderBy('created_at')->get();
        foreach ($pending->take($missing) as $registration) {
            $this->approve($registrations, $organizer, $registration);
            $missing--;
        }

        $alreadyIn = $competition->registrations()->whereIn('status', ['pending', 'approved'])->pluck('team_id');
        $candidates = Team::with(['players', 'manager'])
            ->whereNotIn('id', $alreadyIn)
            ->where('manager_id', '!=', $organizer->id)
            ->whereHas('manager', fn ($query) => $query->whereNull('blocked_at'))
            ->inRandomOrder()
            ->get();

        foreach ($candidates as $team) {
            if ($missing <= 0) {
                break;
            }
            $players = $this->pickPlayers($team, $competition);
            if ($players === null) {
                continue;
            }

            Auth::setUser($team->manager);
            $result = $registrations->register($competition->id, $team->id, $players);
            $registration = $result['registration'];
            $this->line("  + {$team->name} inscrite");

            $this->approve($registrations, $organizer, $registration);
            $missing--;
        }

        $competition->refresh();
        if ($missing > 0) {
            $this->warn("Pas assez d'équipes compatibles (joueurs, gardien, âges) : il en manque encore {$missing}.");
            return self::FAILURE;
        }

        $this->info("« {$competition->name} » est {$this->statusLabel($competition->status)} : "
            . $competition->matches()->count() . ' match(s) au calendrier.');

        if ($this->option('start') && $competition->status === 'ongoing') {
            $match = $competition->matches()->with(['homeTeam', 'awayTeam'])->where('status', 'scheduled')
                ->orderBy('match_date')->orderBy('match_time')->first();
            if ($match) {
                app(MatchCenterService::class)->startMatch($match);
                $this->info("Match démarré : {$match->homeTeam?->name} vs {$match->awayTeam?->name}. Ouvrez /admin/matchs-du-jour (avec ADMIN_LIVE_MODE=true).");
            }
        }

        Auth::forgetGuards();

        return self::SUCCESS;
    }

    private function approve(RegistrationService $registrations, User $organizer, Registration $registration): void
    {
        Auth::setUser($organizer);
        $registrations->approve($registration->id);
        $this->line("  ✓ {$registration->team->name} validée");
    }

    /** Exactement players_per_team joueurs, dont au moins un gardien, tous dans la tranche d'âge ; sinon null */
    private function pickPlayers(Team $team, Competition $competition): ?array
    {
        $eligible = $team->players->filter(function ($player) use ($competition) {
            $age = Carbon::parse($player->birth_date)->age;
            return (!$competition->age_min || $age >= $competition->age_min)
                && (!$competition->age_max || $age <= $competition->age_max);
        });

        $keeper = $eligible->firstWhere('is_goalkeeper', true);
        if (!$keeper || $eligible->count() < $competition->players_per_team) {
            return null;
        }

        return $eligible->where('id', '!=', $keeper->id)
            ->take($competition->players_per_team - 1)
            ->pluck('id')->prepend($keeper->id)->all();
    }

    private function findCompetition(string $search): ?Competition
    {
        $found = \Illuminate\Support\Str::isUuid($search) ? Competition::with('organizer')->find($search) : null;
        if ($found) {
            return $found;
        }

        $matches = Competition::with('organizer')->where('name', 'ilike', $search . '%')->get();
        if ($matches->count() === 1) {
            return $matches->first();
        }

        $this->error($matches->isEmpty()
            ? "Aucun Maracana ne s'appelle « {$search} »."
            : "Plusieurs Maracanas correspondent : " . $matches->pluck('name')->implode(', ') . '. Précisez.');

        return null;
    }

    private function statusLabel(string $status): string
    {
        return ['ongoing' => 'en cours', 'full' => 'complet', 'registration_open' => 'en inscription'][$status] ?? $status;
    }
}
