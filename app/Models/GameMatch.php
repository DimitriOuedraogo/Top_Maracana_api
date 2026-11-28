<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameMatch extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $table = 'matches'; // ← mot réservé PHP

    protected $fillable = [
        'competition_id',
        'group_id',
        'home_team_id',
        'away_team_id',
        'match_date',
        'week_number',
        'day_of_week',
        'match_time',
        'round_type',
        'status',
        'started_at',
        'forfeit_winner_id',
        'status_reason',
    ];

    protected $casts = [
        'match_date' => 'date:Y-m-d',
        'started_at' => 'datetime',
        'reminder_day_sent_at' => 'datetime',
        'reminder_soon_sent_at' => 'datetime',
    ];

    protected $hidden = [
        'reminder_day_sent_at',
        'reminder_soon_sent_at',
    ];

    protected static function booted(): void
    {
        // Nouvel horaire : les rappels sont à refaire
        static::updating(function (GameMatch $match) {
            $sameTime = substr((string) $match->getOriginal('match_time'), 0, 5) === substr((string) $match->match_time, 0, 5);

            if ($match->isDirty('match_date') || !$sameTime) {
                $match->reminder_day_sent_at = null;
                $match->reminder_soon_sent_at = null;
            }
        });
    }

    /**
     * Résultat à saisir : match encore programmé dont le coup d'envoi est passé de plus de
     * admin.late_match_minutes (heure locale des matchs), hors Maracana suspendu.
     */
    public function scopeAwaitingResult(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $limit = now(config('matches.timezone'))->subMinutes((int) config('admin.late_match_minutes'));

        $query->where('matches.status', 'scheduled')
            ->where(fn ($query) => $query->where('match_date', '<', $limit->toDateString())
                ->orWhere(fn ($query) => $query->where('match_date', $limit->toDateString())->where('match_time', '<=', $limit->format('H:i:s'))))
            ->whereHas('competition', fn ($query) => $query->whereNull('suspended_at'));
    }

    /** Coup d'envoi, à l'heure locale des matchs. */
    public function kickoff(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->match_date->toDateString() . ' ' . $this->match_time, config('matches.timezone'));
    }

    /** Minute en cours (chronomètre continu depuis started_at), null si le match n'est pas en cours. */
    public function currentMinute(): ?int
    {
        if ($this->status !== 'ongoing' || $this->started_at === null) {
            return null;
        }

        return intdiv(max(0, (int) $this->started_at->diffInSeconds(now())), 60) + 1;
    }

    /** Match perdu par forfait (décision admin) : score 3-0, plus modifiable par l'organisateur */
    public function isForfeit(): bool
    {
        return $this->forfeit_winner_id !== null;
    }

    /** Refuse toute action de l'organisateur sur un match tranché par l'admin ou dans un Maracana suspendu */
    public function ensureEditableByOrganizer(): void
    {
        $this->competition->ensureNotSuspended();

        if ($this->isForfeit()) {
            throw new \App\Exceptions\ApiException('Ce match a été perdu par forfait sur décision de l\'équipe Top Maracana : il ne peut plus être modifié.', 422, 'match_forfeited');
        }
        if ($this->status === 'cancelled') {
            throw new \App\Exceptions\ApiException('Ce match a été annulé par l\'équipe Top Maracana.', 422, 'match_cancelled');
        }
    }

    public function forfeitWinner(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'forfeit_winner_id');
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }


    public function result(): HasOne
    {
        return $this->hasOne(MatchResult::class, 'match_id');
    }

    public function cards(): HasMany
    {
        return $this->hasMany(MatchCard::class, 'match_id');
    }

    public function goals(): HasMany
    {
        return $this->hasMany(MatchGoal::class, 'match_id');
    }
}