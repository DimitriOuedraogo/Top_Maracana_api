<?php

namespace App\Services;

use App\Events\MatchEventAdded;
use App\Events\MatchEventRemoved;
use App\Events\MatchStarted;
use App\Events\ResultCorrected;
use App\Events\ScoreUpdated;
use App\Jobs\NotifyMatchCaptains;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\MatchCorrection;
use App\Models\MatchGoal;
use App\Models\MatchResult;
use App\Models\Registration;
use App\Services\Scheduling\CompetitionFormat;
use App\Support\MatchPresenter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Centre de match de l'organisateur : démarrage, buts et cartons en direct,
 * corrections d'un match terminé, matchs du jour.
 * Le score est toujours calculé à partir des buts enregistrés.
 */
class MatchCenterService
{
    public function __construct(
        protected GroupStandings $standings,
        protected KnockoutService $knockout,
        protected CompetitionFinisher $finisher
    ) {
    }

    public function show(string $matchId): array
    {
        $match = GameMatch::with(MatchPresenter::RELATIONS)->find($matchId)
            ?? throw new \Exception('Match introuvable.', 404);

        return ['match' => MatchPresenter::detail($match)];
    }

    // ── Démarrer ──────────────────────────────────────────────
    public function start(string $matchId): array
    {
        $match = $this->findForOrganizer($matchId);

        if ($match->competition->status !== 'ongoing') {
            throw new \Exception('Ce Maracana n\'a pas encore démarré : son calendrier n\'est pas encore généré.', 422);
        }
        if ($match->status !== 'scheduled') {
            throw new \Exception($match->status === 'played' ? 'Ce match est déjà terminé.' : 'Ce match a déjà commencé.', 422);
        }

        $this->startMatch($match);

        return ['message' => 'Match démarré.', 'match' => MatchPresenter::detail($match->fresh())];
    }

    /** scheduled → ongoing, started_at = maintenant (aussi utilisé par les anciennes routes) */
    public function startMatch(GameMatch $match): void
    {
        $match->update(['status' => 'ongoing', 'started_at' => now()]);
        broadcast(new MatchStarted($match->fresh()))->toOthers();
    }

    // ── Ajouter un but ou un carton ───────────────────────────
    /**
     * @param array{type: string, player_id?: ?string, team_id?: ?string, minute?: ?int, own_goal?: bool} $data
     * @param bool $autoStart anciennes routes /goals et /cards : démarre le match s'il est encore programmé
     */
    public function addEvent(string $matchId, array $data, bool $autoStart = false): array
    {
        $match = $this->findForOrganizer($matchId);
        $this->ensureStarted($match, $autoStart);

        $minute = $data['minute'] ?? $match->currentMinute()
            ?? throw new \Exception('Précisez la minute de l\'événement.', 422);
        $ownGoal = (bool) ($data['own_goal'] ?? false);
        [$playerTeamId, $creditedTeamId] = $this->resolveTeams($match, $data, $ownGoal);

        if ($data['type'] !== 'goal' && MatchCard::where('match_id', $match->id)->where('player_id', $data['player_id'])->where('card_type', 'red')->exists()) {
            throw new \Exception('Ce joueur a déjà reçu un carton rouge.', 422);
        }

        return DB::transaction(function () use ($match, $data, $minute, $ownGoal, $playerTeamId, $creditedTeamId) {
            $isCorrection = $match->status === 'played';
            $before = MatchPresenter::score($match);

            $model = $data['type'] === 'goal'
                ? MatchGoal::create([
                    'match_id' => $match->id, 'team_id' => $creditedTeamId,
                    'player_id' => $data['player_id'] ?? null, 'own_goal' => $ownGoal, 'minute' => $minute,
                ])
                : MatchCard::create([
                    'match_id' => $match->id, 'team_id' => $playerTeamId, 'player_id' => $data['player_id'],
                    'card_type' => $data['type'] === 'red_card' ? 'red' : 'yellow', 'minute' => $minute,
                ]);

            $event = MatchPresenter::event($model);
            unset($event['created_at']);
            $match = $this->refreshScore($match);

            if ($isCorrection) {
                $this->applyCorrection($match, $before, 'event_added', $event);
            }

            broadcast(new MatchEventAdded($match, $event, $isCorrection))->toOthers();
            $this->afterScoreChange($match, $before, $isCorrection, 'event_added', $event);

            return [
                'message' => $isCorrection ? 'Résultat corrigé.' : ($data['type'] === 'goal' ? 'But enregistré.' : 'Carton enregistré.'),
                'event'   => $event,
                'match'   => MatchPresenter::detail($match),
            ];
        });
    }

    // ── Supprimer un but ou un carton ─────────────────────────
    public function removeEvent(string $matchId, string $eventId): array
    {
        $match = $this->findForOrganizer($matchId);

        $model = MatchGoal::where('match_id', $match->id)->find($eventId)
            ?? MatchCard::where('match_id', $match->id)->find($eventId)
            ?? throw new \Exception('Événement introuvable pour ce match.', 404);

        return DB::transaction(function () use ($match, $model) {
            $isCorrection = $match->status === 'played';
            $before = MatchPresenter::score($match);
            $event = MatchPresenter::event($model);
            unset($event['created_at']);

            $model->delete();
            $match = $this->refreshScore($match);

            if ($isCorrection) {
                $this->applyCorrection($match, $before, 'event_removed', $event);
            }

            broadcast(new MatchEventRemoved($match, ['event' => $event, 'is_correction' => $isCorrection]))->toOthers();
            $this->afterScoreChange($match, $before, $isCorrection, 'event_removed', $event);

            return [
                'message' => $isCorrection ? 'Résultat corrigé.' : 'Événement supprimé.',
                'event'   => $event,
                'match'   => MatchPresenter::detail($match),
            ];
        });
    }

    // ── Matchs du jour de l'organisateur ──────────────────────
    public function todayForOrganizer(): array
    {
        $competitionIds = Competition::where('organizer_id', Auth::id())->pluck('id');

        $matches = GameMatch::with(['competition', 'group', 'homeTeam', 'awayTeam', 'result', 'goals'])
            ->whereIn('competition_id', $competitionIds)
            ->where(fn ($q) => $q->whereDate('match_date', today())->orWhere('status', 'ongoing'))
            ->get()
            // En cours d'abord, puis par date et heure
            ->sortBy([
                fn ($a, $b) => ($b->status === 'ongoing') <=> ($a->status === 'ongoing'),
                fn ($a, $b) => [$a->match_date?->toDateString(), $a->match_time] <=> [$b->match_date?->toDateString(), $b->match_time],
            ])
            ->values();

        return [
            'date'    => today()->toDateString(),
            'matches' => $matches->map(fn (GameMatch $m) => MatchPresenter::summary($m))->all(),
        ];
    }

    // ── Outils partagés avec la clôture ───────────────────────
    public function findForOrganizer(string $matchId): GameMatch
    {
        $match = GameMatch::with(['competition', 'goals', 'result'])->find($matchId)
            ?? throw new \Exception('Match introuvable.', 404);

        if ($match->competition->organizer_id !== Auth::id()) {
            throw new \Exception('Seul l\'organisateur peut gérer ce match.', 403);
        }

        return $match;
    }

    /** Score enregistré (match_results) = buts enregistrés ; les tirs au but sont conservés. */
    public function refreshScore(GameMatch $match): GameMatch
    {
        $match->load('goals');
        $score = MatchPresenter::score($match);

        MatchResult::updateOrCreate(['match_id' => $match->id], ['home_score' => $score['home'], 'away_score' => $score['away']]);

        return $match->fresh(MatchPresenter::RELATIONS);
    }

    private function ensureStarted(GameMatch $match, bool $autoStart): void
    {
        if ($match->status === 'scheduled' && $autoStart) {
            $this->startMatch($match);
            $match->refresh();
        } elseif ($match->status === 'scheduled') {
            throw new \Exception('Ce match n\'a pas encore commencé : démarrez-le avant d\'enregistrer un événement.', 422);
        } elseif ($match->status === 'postponed') {
            throw new \Exception('Ce match est reporté.', 422);
        }
    }

    /**
     * Équipe du joueur et équipe à qui le but compte, à partir des joueurs inscrits pour ce Maracana.
     *
     * @return array{0: ?string, 1: ?string} [équipe du joueur, équipe créditée]
     */
    private function resolveTeams(GameMatch $match, array $data, bool $ownGoal): array
    {
        $teams = [$match->home_team_id, $match->away_team_id];
        $playerId = $data['player_id'] ?? null;
        $teamId = $data['team_id'] ?? null;

        if ($playerId === null) {
            if ($data['type'] !== 'goal') {
                throw new \Exception('Indiquez le joueur sanctionné.', 422);
            }
            if ($teamId === null) {
                throw new \Exception('Indiquez le buteur, ou l\'équipe pour un but non attribué.', 422);
            }
            if ($ownGoal) {
                throw new \Exception('Un but contre son camp doit préciser le joueur.', 422);
            }
            if (!in_array($teamId, $teams, true)) {
                throw new \Exception('Cette équipe ne joue pas ce match.', 422);
            }

            return [null, $teamId];
        }

        $playerTeamId = collect($teams)->first(fn ($team) => Registration::where('competition_id', $match->competition_id)
            ->where('team_id', $team)->where('status', 'approved')
            ->whereHas('players', fn ($q) => $q->where('players.id', $playerId))->exists())
            ?? throw new \Exception('Ce joueur ne fait pas partie des joueurs inscrits pour ce match.', 422);

        if ($teamId !== null && $teamId !== $playerTeamId) {
            throw new \Exception('Ce joueur n\'appartient pas à cette équipe.', 422);
        }
        if ($ownGoal && $data['type'] !== 'goal') {
            throw new \Exception('« Contre son camp » ne s\'applique qu\'à un but.', 422);
        }

        $opponent = $playerTeamId === $match->home_team_id ? $match->away_team_id : $match->home_team_id;

        return [$playerTeamId, $ownGoal ? $opponent : $playerTeamId];
    }

    /**
     * Règles de correction d'un match terminé (lève 422, la transaction est alors annulée),
     * puis mise à jour du classement / de la phase finale et traçabilité.
     */
    private function applyCorrection(GameMatch $match, array $before, string $action, array $event): void
    {
        $competition = Competition::find($match->competition_id);
        $after = MatchPresenter::score($match);

        if ($match->round_type === 'group') {
            if ($competition->status === 'finished') {
                throw new \Exception('Le tournoi est terminé : ce résultat ne peut plus être corrigé.', 422);
            }
            if (GameMatch::where('competition_id', $competition->id)->where('round_type', '!=', 'group')->exists()) {
                throw new \Exception('La phase finale est déjà programmée : les résultats des poules ne peuvent plus être corrigés.', 422);
            }

            $this->standings->recompute($match->group_id);
        } else {
            $penalties = MatchPresenter::penalties($match);
            $winnerBefore = $this->winnerFor($match, $before, $penalties);
            $winnerAfter = $this->knockout->winnerOf($match);

            $nextRound = CompetitionFormat::nextRound($match->round_type);
            $locked = $competition->status === 'finished'
                || ($nextRound && GameMatch::where('competition_id', $competition->id)->where('round_type', $nextRound)->exists());

            if ($winnerBefore !== $winnerAfter && $locked) {
                throw new \Exception('Le tour suivant est déjà programmé avec ce vainqueur.', 422);
            }

            if ($competition->status === 'finished') {
                $this->finisher->refreshTopScorer($competition);
            } elseif ($winnerBefore !== $winnerAfter) {
                // Tour pas encore créé : il le sera avec le nouveau vainqueur (ou attend les tirs au but)
                $this->knockout->advance($match);
            }
        }

        MatchCorrection::create([
            'match_id'     => $match->id,
            'user_id'      => Auth::id(),
            'action'       => $action,
            'event'        => $event,
            'score_before' => $before,
            'score_after'  => $after,
        ]);
    }

    private function afterScoreChange(GameMatch $match, array $before, bool $isCorrection, string $action, array $event): void
    {
        if ($event['type'] === 'goal') {
            broadcast(new ScoreUpdated($match))->toOthers();
        }

        if ($isCorrection) {
            broadcast(new ResultCorrected($match, ['action' => $action, 'event' => $event, 'score_before' => $before]))->toOthers();

            // Correction d'un carton : tracée et diffusée, mais le résultat n'a pas changé
            if (MatchPresenter::score($match) !== $before) {
                NotifyMatchCaptains::dispatch($match->id, NotifyMatchCaptains::RESULT_CORRECTED)->afterCommit();
            }
        }
    }

    private function winnerFor(GameMatch $match, array $score, ?array $penalties): ?string
    {
        if ($score['home'] !== $score['away']) {
            return $score['home'] > $score['away'] ? $match->home_team_id : $match->away_team_id;
        }
        if ($penalties === null || $penalties['home'] === $penalties['away']) {
            return null;
        }

        return $penalties['home'] > $penalties['away'] ? $match->home_team_id : $match->away_team_id;
    }
}
