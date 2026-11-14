<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Joueur d'une équipe. Retiré de l'effectif, il est archivé (deleted_at) et non supprimé :
 * ses buts, cartons et sélections restent dans l'historique.
 */
class Player extends Model
{
    use HasUuids, SoftDeletes;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'team_id',
        'full_name',
        'birth_date',
        'is_goalkeeper',
    ];

    protected $casts = [
        'birth_date' => 'date',
    ];

    protected $hidden = ['deleted_at'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function registrations(): BelongsToMany
    {
        return $this->belongsToMany(Registration::class, 'registration_players')
                    ->withTimestamps();
    }

    public function goals(): HasMany
    {
        return $this->hasMany(MatchGoal::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(MatchCard::class);
    }
}