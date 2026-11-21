<?php

namespace App\Support;

use App\Models\GameMatch;
use App\Models\MatchCard;
use App\Models\MatchGoal;
use App\Models\Registration;

/**
 * Format JSON d'un match pour le centre de match (réponses, lecture, événements Reverb).
 */
final class MatchPresenter
{
    /** Relations à charger avant detail() */
    public const RELATIONS = ['competition', 'group', 'homeTeam', 'awayTeam', 'result', 'goals.player', 'cards.player'];

    /**
     * Détail complet. Les clés historiques (result, goals, cards…) sont conservées
     * pour les anciennes versions de l'app ; les nouvelles sont score, penalties,
     * current_minute, events et selected_players.
     */
    public static function detail(GameMatch $match): array
    {
        $match->loadMissing(self::RELATIONS);

        return $match->toArray() + [
            'score'            => self::score($match),
            'penalties'        => self::penalties($match),
            'current_minute'   => $match->currentMinute(),
            'events'           => self::events($match),
            'selected_players' => [
                'home' => self::selectedPlayers($match->competition_id, $match->home_team_id),
                'away' => self::selectedPlayers($match->competition_id, $match->away_team_id),
            ],
        ];
    }

    /** Résumé (matchs du jour) */
    public static function summary(GameMatch $match): array
    {
        $match->loadMissing(['competition', 'group', 'homeTeam', 'awayTeam', 'result']);

        return [
            'id'             => $match->id,
            'competition'    => ['id' => $match->competition->id, 'name' => $match->competition->name],
            'round_type'     => $match->round_type,
            'group'          => $match->group ? ['id' => $match->group->id, 'name' => $match->group->name] : null,
            'match_date'     => $match->match_date?->toDateString(),
            'match_time'     => $match->match_time,
            'status'         => $match->status,
            'status_reason'  => $match->status_reason,
            'forfeit_winner_id' => $match->forfeit_winner_id,
            'started_at'     => self::date($match->started_at),
            'current_minute' => $match->currentMinute(),
            'home_team'      => self::team($match->homeTeam),
            'away_team'      => self::team($match->awayTeam),
            'score'          => self::score($match),
            'penalties'      => self::penalties($match),
        ];
    }

    /** État minimal diffusé avec les événements Reverb */
    public static function state(GameMatch $match): array
    {
        return [
            'match_id'       => $match->id,
            'competition_id' => $match->competition_id,
            'status'         => $match->status,
            'status_reason'  => $match->status_reason,
            'forfeit_winner_id' => $match->forfeit_winner_id,
            'started_at'     => self::date($match->started_at),
            'current_minute' => $match->currentMinute(),
            'score'          => self::score($match),
            'penalties'      => self::penalties($match),
        ];
    }

    /**
     * Score d'un match du programme : score null tant que le match n'a pas commencé.
     * Charger goals et result en amont (eager loading) pour éviter une requête par match.
     */
    public static function scoreboard(GameMatch $match): array
    {
        return [
            'score'          => in_array($match->status, ['ongoing', 'played'], true) ? self::score($match) : null,
            'penalties'      => self::penalties($match),
            'current_minute' => $match->currentMinute(),
        ];
    }

    /** @return array{home: int, away: int} calculé à partir des buts */
    /** Score réglementaire d'un forfait */
    public const FORFEIT_SCORE = 3;

    public static function score(GameMatch $match): array
    {
        if ($match->forfeit_winner_id) {
            $homeWins = $match->forfeit_winner_id === $match->home_team_id;

            return ['home' => $homeWins ? self::FORFEIT_SCORE : 0, 'away' => $homeWins ? 0 : self::FORFEIT_SCORE];
        }

        $goals = $match->relationLoaded('goals') ? $match->goals : $match->goals()->get();

        return [
            'home' => $goals->where('team_id', $match->home_team_id)->count(),
            'away' => $goals->where('team_id', $match->away_team_id)->count(),
        ];
    }

    public static function penalties(GameMatch $match): ?array
    {
        $result = $match->relationLoaded('result') ? $match->result : $match->result()->first();

        return $result?->home_penalty_score === null ? null : [
            'home' => $result->home_penalty_score,
            'away' => $result->away_penalty_score,
        ];
    }

    /** Buts et cartons dans l'ordre du match */
    public static function events(GameMatch $match): array
    {
        $match->loadMissing(['goals.player', 'cards.player']);

        // toBase() : collections simples (merge() sur une collection Eloquent attend des modèles)
        return $match->goals->toBase()->map(fn (MatchGoal $g) => self::event($g))
            ->merge($match->cards->toBase()->map(fn (MatchCard $c) => self::event($c)))
            ->sortBy([['minute', 'asc'], ['created_at', 'asc']])
            ->map(fn (array $e) => collect($e)->except('created_at')->all())
            ->values()->all();
    }

    /** { id, type, minute, player: {id, full_name} | null, team_id, own_goal } */
    public static function event(MatchGoal|MatchCard $event): array
    {
        $event->loadMissing('player');

        return [
            'id'         => $event->id,
            'type'       => $event instanceof MatchGoal ? 'goal' : ($event->card_type === 'red' ? 'red_card' : 'yellow_card'),
            'minute'     => $event->minute,
            'player'     => $event->player ? ['id' => $event->player->id, 'full_name' => $event->player->full_name] : null,
            'team_id'    => $event->team_id,
            'own_goal'   => $event instanceof MatchGoal ? (bool) $event->own_goal : false,
            'created_at' => $event->created_at?->getTimestamp(),
        ];
    }

    /** Joueurs inscrits pour ce Maracana (sélection de l'inscription approuvée) */
    public static function selectedPlayers(string $competitionId, string $teamId): array
    {
        $registration = Registration::with('players')
            ->where('competition_id', $competitionId)
            ->where('team_id', $teamId)
            ->where('status', 'approved')
            ->first();

        return $registration?->players
            ->sortBy([['is_goalkeeper', 'desc'], ['full_name', 'asc']])
            ->map(fn ($p) => ['id' => $p->id, 'full_name' => $p->full_name, 'is_goalkeeper' => (bool) $p->is_goalkeeper])
            ->values()->all() ?? [];
    }

    private static function team($team): ?array
    {
        return $team ? ['id' => $team->id, 'name' => $team->name, 'logo' => $team->logo] : null;
    }

    /** ISO 8601 complet avec fuseau, ex. 2026-10-29T15:27:41.000000Z */
    private static function date($date): ?string
    {
        return $date?->toJSON();
    }
}
