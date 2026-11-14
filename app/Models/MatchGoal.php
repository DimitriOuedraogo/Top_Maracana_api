<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchGoal extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    // team_id : l'équipe à qui le but compte (pour un contre son camp, l'adversaire du joueur)
    protected $fillable = [
        'match_id',
        'team_id',
        'player_id',
        'own_goal',
        'minute',
    ];

    protected $casts = [
        'own_goal' => 'boolean',
    ];

    public function match(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class, 'match_id');
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class)->withTrashed();
    }
}