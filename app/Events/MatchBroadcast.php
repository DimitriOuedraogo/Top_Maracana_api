<?php

namespace App\Events;

use App\Models\GameMatch;
use App\Support\MatchPresenter;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Événement de match diffusé sur les canaux publics match.{id} et competition.{id}.
 * L'état du match est figé à la création : l'événement passe par la file d'attente
 * et doit refléter le moment de l'action, pas celui de l'envoi.
 */
abstract class MatchBroadcast implements ShouldBroadcast
{
    use Dispatchable;

    public string $matchId;
    public string $competitionId;
    public array $payload;

    public function __construct(GameMatch $match, array $extra = [])
    {
        $this->matchId = $match->id;
        $this->competitionId = $match->competition_id;
        $this->payload = MatchPresenter::state($match) + $extra;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('match.' . $this->matchId),
            new Channel('competition.' . $this->competitionId),
        ];
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }

    public function broadcastAs(): string
    {
        return class_basename(static::class);
    }
}
