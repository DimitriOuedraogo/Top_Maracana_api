<?php

namespace App\Services;

use App\Events\MatchClosed;
use App\Events\ScoreUpdated;
use App\Exceptions\ApiException;
use App\Jobs\NotifyMatchCaptains;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\MatchResult;
use App\Services\Scheduling\CompetitionScheduler;
use App\Services\Scheduling\SchedulePlanner;
use App\Support\MatchPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MatchService
{
    public function __construct(
        protected CompetitionScheduler $scheduler,
        protected KnockoutService $knockout,
        protected MatchCenterService $center,
        protected GroupStandings $standings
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

    // ── Ancienne route : ajouter un but (démarre le match s'il est encore programmé) ──
    public function addGoal(string $matchId, array $data): array
    {
        $this->rejectIfPlayed($matchId);

        $result = $this->center->addEvent($matchId, [
            'type' => 'goal', 'player_id' => $data['player_id'], 'minute' => $data['minute'],
        ], autoStart: true);

        return [
            'message' => 'But ajouté avec succès.',
            'scorer'  => $result['event']['player']['full_name'] ?? null,
            'minute'  => $data['minute'],
            'result'  => MatchResult::where('match_id', $matchId)->first(),
            'match'   => $result['match'],
        ];
    }

    // ── Ancienne route : ajouter un carton (démarre le match s'il est encore programmé) ──
    public function addCard(string $matchId, array $data): array
    {
        $this->rejectIfPlayed($matchId);

        $result = $this->center->addEvent($matchId, [
            'type'      => $data['card_type'] === 'red' ? 'red_card' : 'yellow_card',
            'player_id' => $data['player_id'],
            'minute'    => $data['minute'],
        ], autoStart: true);

        return [
            'message' => 'Carton ajouté avec succès.',
            'card'    => MatchCard::with('player')->find($result['event']['id']),
            'match'   => $result['match'],
        ];
    }

    // ── Clôturer le match ─────────────────────────────────────
    public function closeMatch(string $matchId): array
    {
        $match = $this->center->findForOrganizer($matchId);

        if ($match->status === 'played') {
            throw new \Exception('Ce match est déjà clôturé.', 400);
        }
        if ($match->status === 'postponed') {
            throw new \Exception('Ce match est reporté.', 422);
        }

        // Tout ou rien : score, classement, statut et éventuel tour suivant ou fin de compétition
        return DB::transaction(function () use ($match) {
            // Ancienne app : clôture d'un match jamais démarré
            if ($match->status === 'scheduled') {
                $this->center->startMatch($match);
            }

            $match = $this->center->refreshScore($match);
            $match->update(['status' => 'played']);

            if ($match->group_id) {
                $this->standings->recompute($match->group_id);
            }

            // Tour suivant créé automatiquement dès que ses équipes sont connues, ou fin de compétition
            $nextStep = $this->knockout->advance($match);

            $match = $match->fresh(MatchPresenter::RELATIONS);
            broadcast(new ScoreUpdated($match))->toOthers();
            broadcast(new MatchClosed($match, ['next_step' => $nextStep]))->toOthers();

            // Match nul de phase finale : le résultat sera envoyé après les tirs au but
            if ($nextStep !== 'awaiting_penalties') {
                NotifyMatchCaptains::dispatch($match->id, NotifyMatchCaptains::MATCH_RESULT)->afterCommit();
            }

            $score = MatchPresenter::score($match);

            return [
                'next_step'  => $nextStep,
                'message'    => 'Match clôturé avec succès.',
                'home_team'  => $match->homeTeam->name,
                'away_team'  => $match->awayTeam->name,
                'home_score' => $score['home'],
                'away_score' => $score['away'],
                'result'     => $score['home'] > $score['away']
                    ? $match->homeTeam->name . ' gagne'
                    : ($score['home'] < $score['away'] ? $match->awayTeam->name . ' gagne' : 'Match nul'),
                'match'      => MatchPresenter::detail($match),
            ];
        });
    }

    /**
     * Résultat complet saisi d'un coup (match non suivi en direct) : buts, cartons, tirs au but.
     * Match pas encore terminé : enregistré puis clôturé. Match terminé : correction.
     */
    public function submitResult(string $matchId, array $data): array
    {
        $match = $this->center->findForOrganizer($matchId);

        if ($match->status === 'played') {
            return $this->center->correctResult($match, $data);
        }
        if ($match->status === 'postponed') {
            throw new \Exception('Ce match est reporté.', 422);
        }
        if ($match->competition->status !== 'ongoing') {
            throw new \Exception('Ce Maracana n\'a pas encore démarré : son calendrier n\'est pas encore généré.', 422);
        }
        if ($match->match_date?->isAfter(today()) && !$this->allowsFutureResults()) {
            throw new ApiException('Ce match n\'a pas encore eu lieu.', 422, 'match_not_played_yet');
        }

        $resolved = $this->center->resolveResult($match, $data);

        return DB::transaction(function () use ($match, $resolved) {
            $this->center->writeResult($match, $resolved);

            return ['message' => 'Résultat enregistré.'] + $this->closeMatch($match->id);
        });
    }

    // Simulation de tournois (ALLOW_FUTURE_RESULTS), jamais en production
    private function allowsFutureResults(): bool
    {
        return config('matches.allow_future_results') && !app()->environment('production');
    }

    // Anciennes routes : un match terminé ne se modifie pas par /goals ou /cards (corrections : /events)
    private function rejectIfPlayed(string $matchId): void
    {
        if ($this->center->findForOrganizer($matchId)->status === 'played') {
            throw new \Exception('Ce match est déjà clôturé.', 400);
        }
    }
}
