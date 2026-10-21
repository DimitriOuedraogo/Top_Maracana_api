<?php

namespace App\Services;

use App\Events\MatchEventAdded;
use App\Events\ScoreUpdated;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchResult;
use App\Models\MatchCard;
use App\Models\MatchGoal;
use App\Services\Scheduling\CompetitionScheduler;
use App\Services\Scheduling\SchedulePlanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MatchService
{
    public function __construct(
        protected CompetitionScheduler $scheduler,
        protected KnockoutService $knockout
    ) {
    }

    public function generate(Competition $competition, Collection $groups): void
    {
        // Tous les matchs de chaque groupe (Round Robin)
        $fixtures = [];
        foreach ($groups as $group) {
            foreach (SchedulePlanner::roundRobin($group->teams->pluck('id')->all()) as $fixture) {
                $fixtures[] = $fixture + [
                    'competition_id' => $competition->id,
                    'group_id'       => $group->id,
                    'round_type'     => 'group',
                    'status'         => 'scheduled',
                ];
            }
        }

        // Placement à partir de la date de début, ou de demain si elle est déjà passée
        $start = $this->scheduler->effectiveStart($competition);
        $placements = SchedulePlanner::forCompetition($competition)->plan($fixtures, $start);

        // Maracana complet en retard : le calendrier est décalé, la date de début suit le premier match
        if (CarbonImmutable::parse($competition->start_date)->lessThan($start)) {
            $competition->update(['start_date' => $placements[0]['match_date']]);
            $start = CarbonImmutable::parse($placements[0]['match_date']);
        }

        foreach ($placements as $placement) {
            GameMatch::create($placement + SchedulePlanner::calendarFields($start, $placement['match_date']));
        }

        $this->scheduler->refreshEndDate($competition);
    }

    // ── Ajouter un but ────────────────────────────────────────
    public function addGoal(string $matchId, array $data): array
    {
        $match = GameMatch::with(['homeTeam', 'awayTeam', 'result', 'competition'])->find($matchId);

        if (!$match) {
            throw new \Exception('Match introuvable.', 404);
        }

        if ($match->status === 'played') {
            throw new \Exception('Ce match est déjà clôturé.', 400);
        }


        // ← Vérifier que c'est bien l'organisateur
        $this->checkOrganizer($match);

        // Vérifier que le joueur appartient à une des deux équipes
        $player = \App\Models\Player::find($data['player_id']);

        if (!$player) {
            throw new \Exception('Joueur introuvable.', 404);
        }

        if (!in_array($player->team_id, [$match->home_team_id, $match->away_team_id])) {
            throw new \Exception('Ce joueur n\'appartient pas à ce match.', 400);
        }

        // Créer ou récupérer le résultat du match
        $result = $match->result ?? MatchResult::create([
            'match_id' => $match->id,
            'home_score' => 0,
            'away_score' => 0,
        ]);
        // Stocker le but
        MatchGoal::create([
            'match_id' => $matchId,
            'player_id' => $data['player_id'],
            'minute' => $data['minute'],
        ]);
        // Incrémenter le score de la bonne équipe
        if ($player->team_id === $match->home_team_id) {
            $result->increment('home_score');
        } else {
            $result->increment('away_score');
        }

        broadcast(new MatchEventAdded($matchId, $match->competition_id, 'goal', [
            'player_id' => $data['player_id'],
            'player_name' => $player->full_name,
            'minute' => $data['minute'],
        ]))->toOthers();

        return [
            'message' => 'But ajouté avec succès.',
            'scorer' => $player->full_name,
            'minute' => $data['minute'],
            'result' => $result->fresh(),
        ];
    }

    // ── Ajouter un carton ─────────────────────────────────────
    public function addCard(string $matchId, array $data): array
    {
        $match = GameMatch::with(['homeTeam', 'awayTeam'])->find($matchId);

        if (!$match) {
            throw new \Exception('Match introuvable.', 404);
        }

        if ($match->status === 'played') {
            throw new \Exception('Ce match est déjà clôturé.', 400);
        }

        // ← Vérifier que c'est bien l'organisateur
        $this->checkOrganizer($match);

        // Vérifier que le joueur appartient à une des deux équipes
        $player = \App\Models\Player::find($data['player_id']);

        if (!$player) {
            throw new \Exception('Joueur introuvable.', 404);
        }

        if (!in_array($player->team_id, [$match->home_team_id, $match->away_team_id])) {
            throw new \Exception('Ce joueur n\'appartient pas à ce match.', 400);
        }

        // Vérifier si le joueur a déjà un carton rouge
        $hasRedCard = MatchCard::where('match_id', $matchId)
            ->where('player_id', $data['player_id'])
            ->where('card_type', 'red')
            ->exists();

        if ($hasRedCard) {
            throw new \Exception('Ce joueur a déjà reçu un carton rouge.', 400);
        }

        // Créer le carton
        $card = MatchCard::create([
            'match_id' => $matchId,
            'player_id' => $data['player_id'],
            'card_type' => $data['card_type'],
            'minute' => $data['minute'],
        ]);

        broadcast(new MatchEventAdded($matchId, $match->competition_id, 'card', [
            'player_id' => $data['player_id'],
            'player_name' => $player->full_name,
            'card_type' => $data['card_type'],
            'minute' => $data['minute'],
        ]))->toOthers();

        return [
            'message' => 'Carton ajouté avec succès.',
            'card' => $card->load('player'),
        ];
    }

    // ── Clôturer le match ─────────────────────────────────────
    public function closeMatch(string $matchId): array
    {
        $match = GameMatch::with(['homeTeam', 'awayTeam', 'result', 'competition'])->find($matchId);

        if (!$match) {
            throw new \Exception('Match introuvable.', 404);
        }

        if ($match->status === 'played') {
            throw new \Exception('Ce match est déjà clôturé.', 400);
        }

        // ← 1. Vérifier que c'est bien l'organisateur
        $this->checkOrganizer($match);

        // ← 2. Vérifier que la semaine précédente est complète
        $this->checkPreviousWeekCompleted($match);

        // Tout ou rien : classement, statut et éventuelle fin de compétition
        return DB::transaction(function () use ($match) {
            // Récupérer ou créer le résultat (0-0 si aucun but)
            $result = $match->result ?? MatchResult::create([
                'match_id' => $match->id,
                'home_score' => 0,
                'away_score' => 0,
            ]);

            $homeScore = $result->home_score;
            $awayScore = $result->away_score;

            // Mettre à jour le classement des deux équipes
            $this->updateStandings($match, $homeScore, $awayScore);

            // Passer le match à "played"
            $match->update(['status' => 'played']);
            broadcast(new ScoreUpdated($match->load('result')))->toOthers();

            // Tour suivant créé automatiquement dès que ses équipes sont connues, ou fin de compétition
            $nextStep = $this->knockout->advance($match);

            return [
                'next_step' => $nextStep,
                'message' => 'Match clôturé avec succès.',
                'home_team' => $match->homeTeam->name,
                'away_team' => $match->awayTeam->name,
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'result' => $homeScore > $awayScore
                    ? $match->homeTeam->name . ' gagne'
                    : ($homeScore < $awayScore
                        ? $match->awayTeam->name . ' gagne'
                        : 'Match nul'),
            ];
        });
    }

    private function checkOrganizer(GameMatch $match): void
    {
        $competition = $match->competition;

        if ($competition->organizer_id !== \Illuminate\Support\Facades\Auth::id()) {
            throw new \Exception('Seul l\'organisateur peut gérer ce match.', 403);
        }
    }

    private function checkPreviousWeekCompleted(GameMatch $match): void
    {
        // Semaine 1 → pas de semaine précédente → OK
        if ($match->week_number === 1) {
            return;
        }

        $previousWeek = $match->week_number - 1;

        $unplayedMatches = GameMatch::where('group_id', $match->group_id)
            ->where('week_number', $previousWeek)
            ->where('status', '!=', 'played')
            ->count();

        if ($unplayedMatches > 0) {
            throw new \Exception(
                "Impossible de clôturer ce match. Il reste $unplayedMatches match(s) non clôturé(s) de la semaine $previousWeek.",
                400
            );
        }
    }



    // ── Mettre à jour le classement ───────────────────────────
    private function updateStandings(GameMatch $match, int $homeScore, int $awayScore): void
    {
        // ← Les matchs éliminatoires n'ont pas de groupe → pas de classement à mettre à jour
        if ($match->group_id === null) {
            return;
        }

        $groupId = $match->group_id;
        $homeTeamId = $match->home_team_id;
        $awayTeamId = $match->away_team_id;

        if ($homeScore > $awayScore) {
            // Home team gagne
            $this->updateTeamStats($groupId, $homeTeamId, 'win', $homeScore, $awayScore);
            $this->updateTeamStats($groupId, $awayTeamId, 'loss', $awayScore, $homeScore);
        } elseif ($homeScore < $awayScore) {
            // Away team gagne
            $this->updateTeamStats($groupId, $awayTeamId, 'win', $awayScore, $homeScore);
            $this->updateTeamStats($groupId, $homeTeamId, 'loss', $homeScore, $awayScore);
        } else {
            // Nul
            $this->updateTeamStats($groupId, $homeTeamId, 'draw', $homeScore, $awayScore);
            $this->updateTeamStats($groupId, $awayTeamId, 'draw', $awayScore, $homeScore);
        }
    }

    // ── Mettre à jour les stats d'une équipe ──────────────────
    private function updateTeamStats(
        string $groupId,
        string $teamId,
        string $result,
        int $goalsFor,
        int $goalsAgainst
    ): void {
        $points = match ($result) {
            'win' => 3,
            'draw' => 1,
            'loss' => 0,
        };

        $wins = $result === 'win' ? 1 : 0;
        $draws = $result === 'draw' ? 1 : 0;
        $losses = $result === 'loss' ? 1 : 0;

        DB::table('group_team')
            ->where('group_id', $groupId)
            ->where('team_id', $teamId)
            ->update([
                'played' => DB::raw('played + 1'),
                'win' => DB::raw("win + $wins"),
                'draws' => DB::raw("draws + $draws"),
                'losses' => DB::raw("losses + $losses"),
                'goals_for' => DB::raw("goals_for + $goalsFor"),
                'goals_against' => DB::raw("goals_against + $goalsAgainst"),
                'goal_difference' => DB::raw("goal_difference + " . ($goalsFor - $goalsAgainst)),
                'points' => DB::raw("points + $points"),
            ]);
    }
}
