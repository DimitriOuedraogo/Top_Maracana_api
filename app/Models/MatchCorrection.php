<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trace d'une correction faite sur un match déjà terminé (ajout ou suppression d'un événement).
 */
class MatchCorrection extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'match_id',
        'user_id',
        'action',
        'event',
        'score_before',
        'score_after',
    ];

    protected $casts = [
        'event'        => 'array',
        'score_before' => 'array',
        'score_after'  => 'array',
    ];

    public function match(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class, 'match_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
