<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Player extends Model
{
    use HasUuids;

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