<?php

namespace App\Models;

use App\Support\PrizeDescription;
use App\Support\PublicFile;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Models\Group;
use App\Models\GameMatch;


class Competition extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = [
        'organizer_id',
        'name',
        'location',
        'start_date',
        'end_date',
        'max_teams',
        'players_per_team',
        'registration_fee',
        'prizes',
        'prize_notes',
        'age_min',
        'age_max',
        'poster_image',
        'status',
        'is_verified',
        'matches_per_day',
        'knockout_matches_per_day',
        'has_third_place',
        'winner_id',
        'third_place_id',
        'top_scorer_id',
        'best_player_id',
        'best_goalkeeper_id',
    ];

    // Même valeur par défaut que la colonne, pour qu'elle soit connue avant tout rechargement depuis la base
    protected $attributes = [
        'matches_per_day' => 2,
        'has_third_place' => false,
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'registration_fee' => 'decimal:2',
        'is_verified' => 'boolean',
        'hidden_at' => 'datetime',
        'suspended_at' => 'datetime',
        'knockout_matches_per_day' => 'integer',
        'has_third_place' => 'boolean',
        'prizes' => 'array',
    ];

    protected $hidden = [
        'hidden_reason',
        'created_at',
        'updated_at',
        'poster_image',
    ];

    protected $appends = ['poster_url'];

    protected static function booted(): void
    {
        // TODO: colonne legacy, gardée à jour pour les anciennes versions de l'app (et un éventuel
        // retour arrière du backend). À supprimer avec PrizeDescription quand toutes les apps seront à jour.
        static::saving(function (Competition $competition) {
            $competition->attributes['prize_description'] = PrizeDescription::format(
                $competition->prizes,
                $competition->prize_notes
            );
        });
    }

    // Toujours un tableau dans les réponses, même quand aucun prix n'est défini
    protected function prizes(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null ? [] : json_decode($value, true));
    }

    // Ancien format texte, généré à partir de prizes + prize_notes
    protected function prizeDescription(): Attribute
    {
        return Attribute::get(fn () => PrizeDescription::format($this->prizes, $this->prize_notes));
    }

    public function getPosterUrlAttribute(): ?string
    {
        return PublicFile::url($this->poster_image);
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /** Maracana suspendu par l'équipe Top Maracana : inscriptions, matchs et réglages bloqués (422 competition_suspended) */
    public function ensureNotSuspended(): void
    {
        if ($this->isSuspended()) {
            throw new \App\Exceptions\ApiException(
                'Ce Maracana est suspendu par l\'équipe Top Maracana' . ($this->suspended_reason ? " ({$this->suspended_reason})" : '') . '. Aucune action n\'est possible pour l\'instant.',
                422,
                'competition_suspended'
            );
        }
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function days(): HasMany
    {
        return $this->hasMany(CompetitionDay::class);
    }

    public function timeSlots(): HasMany
    {
        return $this->hasMany(CompetitionTimeSlot::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(GameMatch::class);
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'winner_id');
    }

    public function thirdPlace(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'third_place_id');
    }

    public function topScorer(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'top_scorer_id')->withTrashed();
    }

    public function bestPlayer(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'best_player_id')->withTrashed();
    }

    public function bestGoalkeeper(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'best_goalkeeper_id')->withTrashed();
    }

}