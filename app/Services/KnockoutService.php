<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Group;
use App\Services\Scheduling\CompetitionFormat;
use App\Services\Scheduling\CompetitionScheduler;
use App\Services\Scheduling\SchedulePlanner;
use App\Events\MatchClosed;
use App\Events\ScoreUpdated;
use App\Jobs\NotifyKnockoutStarted;
use App\Jobs\NotifyMatchCaptains;
use App\Notifications\ConvocationMatch;
use App\Support\MatchPresenter;
use App\Support\SmsNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class KnockoutService
{
    private const LAST_ROUNDS = ['third_place', 'final'];

    public function __construct(
        protected CompetitionScheduler $scheduler,
        protected CompetitionFinisher $finisher
    ) {
    }

    // ── Générer les phases éliminatoires ──────────────────────
    public function generateKnockout(string $competitionId): array
    {
        $competition = Competition::with([
            'groups' => fn ($q) => $q->orderBy('name'),
            'groups.teams',
            'matches',
        ])->find($competitionId);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        // Vérifier que c'est l'organisateur
        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Seul l\'organisateur peut générer les phases éliminatoires.', 403);
        }

        // Vérifier que tous les matchs de groupes sont joués
        $this->checkAllGroupMatchesPlayed($competition);

        // Vérifier que les phases éliminatoires n'ont pas déjà été générées
        $knockoutExists = GameMatch::where('competition_id', $competitionId)
            ->where('round_type', '!=', 'group')
            ->exists();

        if ($knockoutExists) {
            throw new \Exception('Les phases éliminatoires ont déjà été générées.', 400);
        }

        // Générer les huitièmes, quarts ou demies selon le nombre de groupes (tout ou rien)
        $matches = DB::transaction(fn () => $this->createFirstRound($competition));

        return [
            'message' => 'Phases éliminatoires générées avec succès.',
            'matches' => $matches,
        ];
    }

    /**
     * Fait avancer la compétition après la clôture d'un match ou la saisie de tirs au but :
     * crée le tour suivant dès que ses équipes sont connues, ou termine la compétition.
     *
     * @return string|null ce qui s'est passé : nom du tour créé, "awaiting_penalties", "finished", ou null
     */
    public function advance(GameMatch $match): ?string
    {
        // Verrou : deux derniers matchs clôturés en même temps ne doivent ni bloquer ni doubler la fin du tournoi
        $competition = Competition::whereKey($match->competition_id)->lockForUpdate()->first();

        if ($competition->status === 'finished') {
            return null;
        }

        // ── Phase de groupes ──
        if ($match->round_type === 'group') {
            // Un match annulé (décision admin) compte comme fait
            $groupStageOver = !GameMatch::where('competition_id', $competition->id)
                ->where('round_type', 'group')
                ->whereNotIn('status', ['played', 'cancelled'])
                ->exists();

            if (!$groupStageOver) {
                return null;
            }

            // Un seul groupe : pas de phase finale, le 1er du groupe gagne
            if ($competition->groups()->count() === 1) {
                $this->finisher->finish($competition, $this->finisher->groupLeaderId($match->group_id));
                return 'finished';
            }

            $alreadyGenerated = GameMatch::where('competition_id', $competition->id)
                ->where('round_type', '!=', 'group')
                ->exists();

            if ($alreadyGenerated) {
                return null;
            }

            $this->createFirstRound($competition);
            return CompetitionFormat::firstKnockoutRound($competition->groups()->count());
        }

        // ── Phase finale : ce match doit être départagé, même si le reste du tour n'est pas joué ──
        if ($this->winnerOf($match->fresh('result')) === null) {
            return 'awaiting_penalties';
        }

        // Finale et petite finale : le tournoi se termine quand elles sont toutes deux départagées
        if (in_array($match->round_type, self::LAST_ROUNDS, true)) {
            return $this->finishIfDecided($competition);
        }

        // Puis le tour doit être entièrement joué et départagé
        $roundMatches = $this->roundMatches($competition->id, $match->round_type);

        if ($roundMatches->contains(fn (GameMatch $m) => $m->status !== 'played')) {
            return null;
        }

        $winners = $roundMatches->map(fn (GameMatch $m) => $this->winnerOf($m));

        if ($winners->contains(null)) {
            return null; // un autre match du tour attend ses tirs au but
        }

        $nextRound = CompetitionFormat::nextRound($match->round_type);

        if (GameMatch::where('competition_id', $competition->id)->where('round_type', $nextRound)->exists()) {
            return null;
        }

        $this->createNextRound($competition, $nextRound, $winners->values()->all());
        return $nextRound;
    }

    // Sans petite finale en base (option désactivée), seule la finale compte
    private function finishIfDecided(Competition $competition): ?string
    {
        $matches = $this->roundMatches($competition->id, self::LAST_ROUNDS);
        $winners = $matches->mapWithKeys(fn (GameMatch $m) => [$m->round_type => $this->winnerOf($m)]);

        if ($matches->contains(fn (GameMatch $m) => $m->status !== 'played') || $winners->contains(null)) {
            return null;
        }

        $this->finisher->finish($competition, $winners['final'], $winners['third_place'] ?? null);

        return 'finished';
    }

    // ── Premier tour : croisement des 2 premiers de chaque groupe ──
    private function createFirstRound(Competition $competition): array
    {
        $competition->load(['groups' => fn ($q) => $q->orderBy('name')]);

        $matches = $this->generateFirstKnockoutRound($competition, $this->getGroupStandings($competition));
        NotifyKnockoutStarted::dispatch($competition->id)->afterCommit();

        return $matches;
    }

    // ── Tour suivant : vainqueur du match 1 contre vainqueur du match 2, etc. ──
    private function createNextRound(Competition $competition, string $round, array $winners): array
    {
        $matchesToSchedule = [];

        for ($i = 0; $i < count($winners); $i += 2) {
            $matchesToSchedule[] = [
                'competition_id' => $competition->id,
                'group_id' => null,
                'home_team_id' => $winners[$i],
                'away_team_id' => $winners[$i + 1],
                'round_type' => $round,
                'status' => 'scheduled',
            ];
        }

        // Petite finale d'abord : elle prend le premier créneau, ou le jour de match précédent
        if ($round === 'final' && $competition->has_third_place) {
            array_unshift($matchesToSchedule, $this->thirdPlaceFixture($competition));
        }

        return $this->scheduleKnockoutMatches($competition, $matchesToSchedule);
    }

    // Les perdants des demies, dans l'ordre du tableau
    private function thirdPlaceFixture(Competition $competition): array
    {
        $losers = $this->roundMatches($competition->id, 'semi')->map(
            fn (GameMatch $m) => $this->winnerOf($m) === $m->home_team_id ? $m->away_team_id : $m->home_team_id
        );

        return [
            'competition_id' => $competition->id,
            'group_id' => null,
            'home_team_id' => $losers[0],
            'away_team_id' => $losers[1],
            'round_type' => 'third_place',
            'status' => 'scheduled',
        ];
    }

    // Matchs d'un ou plusieurs tours dans l'ordre du tableau (= ordre du calendrier)
    private function roundMatches(string $competitionId, string|array $rounds): Collection
    {
        return GameMatch::with(['result', 'homeTeam', 'awayTeam'])
            ->where('competition_id', $competitionId)
            ->whereIn('round_type', (array) $rounds)
            ->orderBy('match_date')
            ->orderBy('match_time')
            ->get();
    }

    // Vainqueur d'un match de phase finale, ou null si nul sans tirs au but décisifs
    public function winnerOf(GameMatch $match): ?string
    {
        $result = $match->result;

        if ($result === null) {
            return null;
        }
        if ($result->home_score !== $result->away_score) {
            return $result->home_score > $result->away_score ? $match->home_team_id : $match->away_team_id;
        }
        if ($result->home_penalty_score === null || $result->home_penalty_score === $result->away_penalty_score) {
            return null;
        }

        return $result->home_penalty_score > $result->away_penalty_score ? $match->home_team_id : $match->away_team_id;
    }

    // ── Vérifier que tous les matchs de groupes sont joués ────
    private function checkAllGroupMatchesPlayed(Competition $competition): void
    {
        $unplayedCount = GameMatch::where('competition_id', $competition->id)
            ->where('round_type', 'group')
            ->whereNotIn('status', ['played', 'cancelled'])
            ->count();

        if ($unplayedCount > 0) {
            throw new \Exception(
                "Impossible de générer les phases éliminatoires. Il reste $unplayedCount match(s) de groupe non clôturé(s).",
                400
            );
        }
    }

    // ── Récupérer le classement final de chaque groupe ────────
    private function getGroupStandings(Competition $competition): array
    {
        $standings = [];

        foreach ($competition->groups as $group) {
            // Récupérer les équipes triées par points, différence de buts, buts marqués
            $teams = DB::table('group_team')
                ->where('group_id', $group->id)
                ->orderByDesc('points')
                ->orderByDesc('goal_difference')
                ->orderByDesc('goals_for')
                ->get();

            $standings[$group->id] = [
                'group' => $group->name,
                'first' => $teams[0]->team_id,  // 1er du groupe
                'second' => $teams[1]->team_id,  // 2ème du groupe
            ];
        }

        return $standings;
    }

    // ── Générer le premier tour éliminatoire ──────────────────
// ── Générer le premier tour éliminatoire ──────────────────
    private function generateFirstKnockoutRound(Competition $competition, array $standings): array
    {
        $groups = array_values($standings);
        $groupCount = count($groups);

        // Déterminer le round_type selon le nombre de groupes (2 → demies, 4 → quarts, 8 → huitièmes)
        $roundType = CompetitionFormat::firstKnockoutRound($groupCount);

        if ($roundType === null) {
            throw new \Exception(
                $groupCount === 1
                    ? 'Cette compétition se joue en un seul groupe : pas de phase finale, le 1er du groupe gagne.'
                    : "Phase finale impossible avec $groupCount groupes (2, 4 ou 8 groupes attendus).",
                400
            );
        }

        // Construire la liste des matchs à planifier
        $matchesToSchedule = [];

        for ($i = 0; $i < $groupCount; $i += 2) {
            $groupA = $groups[$i];
            $groupB = $groups[$i + 1];

            // Match 1 : 1er Groupe A vs 2ème Groupe B
            $matchesToSchedule[] = [
                'competition_id' => $competition->id,
                'group_id' => null,
                'home_team_id' => $groupA['first'],
                'away_team_id' => $groupB['second'],
                'round_type' => $roundType,
                'status' => 'scheduled',
            ];

            // Match 2 : 1er Groupe B vs 2ème Groupe A
            $matchesToSchedule[] = [
                'competition_id' => $competition->id,
                'group_id' => null,
                'home_team_id' => $groupB['first'],
                'away_team_id' => $groupA['second'],
                'round_type' => $roundType,
                'status' => 'scheduled',
            ];
        }

        return $this->scheduleKnockoutMatches($competition, $matchesToSchedule);
    }

    // ── Planifier les matchs éliminatoires ───────────────────
    private function scheduleKnockoutMatches(Competition $competition, array $matchesToSchedule): array
    {
        // Même planificateur que la phase de groupes : au plus tôt 2 jours après le dernier match, et pas avant demain
        $lastMatchDate = GameMatch::where('competition_id', $competition->id)->max('match_date');

        $placements = SchedulePlanner::forCompetition($competition)->planKnockoutRound(
            $matchesToSchedule,
            CarbonImmutable::parse($lastMatchDate),
            CarbonImmutable::tomorrow()
        );

        $start = CarbonImmutable::parse($competition->start_date);
        $createdMatches = [];

        foreach ($placements as $placement) {
            $created = GameMatch::create($placement + SchedulePlanner::calendarFields($start, $placement['match_date']));
            $createdMatches[] = $created->load(['homeTeam', 'awayTeam']);

            SmsNotifications::toTeams('convocation', [$created->homeTeam, $created->awayTeam],
                fn () => (new ConvocationMatch($created))->afterCommit());
        }

        $this->scheduler->refreshEndDate($competition);

        return $createdMatches;
    }

    // ── Générer le tour suivant après clôture d'un tour ───────
    public function generateNextRound(string $competitionId): array
    {
        $competition = Competition::find($competitionId);

        if (!$competition) {
            throw new \Exception('Compétition introuvable.', 404);
        }

        if ($competition->organizer_id !== Auth::id()) {
            throw new \Exception('Seul l\'organisateur peut générer le tour suivant.', 403);
        }

        // Trouver le dernier round joué
        $lastRound = GameMatch::where('competition_id', $competitionId)
            ->where('round_type', '!=', 'group')
            ->whereIn('round_type', ['round_of_16', 'quarter', 'semi'])
            ->orderByDesc('created_at')
            ->value('round_type');

        if (!$lastRound) {
            throw new \Exception('Aucune phase éliminatoire trouvée.', 404);
        }

        // Vérifier que tous les matchs du dernier round sont joués
        $unplayed = GameMatch::where('competition_id', $competitionId)
            ->where('round_type', $lastRound)
            ->where('status', '!=', 'played')
            ->count();

        if ($unplayed > 0) {
            throw new \Exception(
                "Il reste $unplayed match(s) non clôturé(s) pour ce tour.",
                400
            );
        }

        // Déterminer le prochain round
        $nextRound = CompetitionFormat::nextRound($lastRound)
            ?? throw new \Exception('La compétition est terminée.', 400);

        // Vérifier que le prochain round n'existe pas déjà
        $nextRoundExists = GameMatch::where('competition_id', $competitionId)
            ->where('round_type', $nextRound)
            ->exists();

        if ($nextRoundExists) {
            throw new \Exception(
                'Les matchs de ce tour ont déjà été générés.',
                400
            );
        }

        // Récupérer les gagnants du dernier round
        $winners = $this->getRoundWinners($competitionId, $lastRound);

        // Générer les matchs du prochain round
        $matches = DB::transaction(fn () => $this->createNextRound($competition, $nextRound, $winners));

        return [
            'message' => 'Tour suivant généré : ' . strtoupper($nextRound),
            'round' => $nextRound,
            'matches' => $matches,
        ];
    }

    // ── Récupérer les gagnants d'un round ─────────────────────
    private function getRoundWinners(string $competitionId, string $round): array
    {
        $winners = [];

        foreach ($this->roundMatches($competitionId, $round) as $match) {
            $winners[] = $this->winnerOf($match) ?? throw new \Exception(
                "Le match entre {$match->homeTeam->name} et {$match->awayTeam->name} est nul. Saisissez les tirs au but.",
                400
            );
        }

        return $winners;
    }

    // ── Saisir les tirs au but ────────────────────────────────
    public function addPenalties(string $matchId, array $data): array
    {
        $match = GameMatch::with(['homeTeam', 'awayTeam', 'result', 'competition'])->find($matchId);

        if (!$match) {
            throw new \Exception('Match introuvable.', 404);
        }

        $match->ensureEditableByOrganizer();

        if ($match->competition->organizer_id !== Auth::id()) {
            throw new \Exception('Seul l\'organisateur peut saisir les tirs au but.', 403);
        }

        if ($match->round_type === 'group') {
            throw new \Exception('Les tirs au but ne sont pas autorisés en phase de groupes.', 400);
        }

        if ($match->status !== 'played') {
            throw new \Exception('Clôturez d\'abord le match avant de saisir les tirs au but.', 400);
        }

        $result = $match->result;

        if (!$result || $result->home_score !== $result->away_score) {
            throw new \Exception('Les tirs au but ne sont nécessaires qu\'en cas de match nul.', 400);
        }

        if ($data['home_penalty'] === $data['away_penalty']) {
            throw new \Exception('Les tirs au but ne peuvent pas être nuls.', 400);
        }

        // Les tirs au but départagent le match : la compétition peut avancer (tour suivant ou fin)
        $nextStep = DB::transaction(function () use ($result, $data, $match) {
            $result->update([
                'home_penalty_score' => $data['home_penalty'],
                'away_penalty_score' => $data['away_penalty'],
            ]);

            $nextStep = $this->advance($match);

            $fresh = $match->fresh(MatchPresenter::RELATIONS);
            broadcast(new ScoreUpdated($fresh))->toOthers();
            broadcast(new MatchClosed($fresh, ['next_step' => $nextStep]))->toOthers();

            // Résultat envoyé aux capitaines une fois le match départagé (pas à la clôture d'un nul)
            NotifyMatchCaptains::dispatch($match->id, NotifyMatchCaptains::MATCH_RESULT)->afterCommit();

            return $nextStep;
        });

        $winner = $data['home_penalty'] > $data['away_penalty']
            ? $match->homeTeam->name
            : $match->awayTeam->name;

        return [
            'message' => 'Tirs au but enregistrés.',
            'home_penalty' => $data['home_penalty'],
            'away_penalty' => $data['away_penalty'],
            'winner' => $winner,
            'next_step' => $nextStep,
            'match' => MatchPresenter::detail($match->fresh(MatchPresenter::RELATIONS)),
        ];
    }
}