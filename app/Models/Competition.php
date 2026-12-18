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

    public const DRAFT = 'draft';
    public const PENDING_REVIEW = 'pending_review';
    public const FAILED = 'failed';

    /** Pas (ou plus) publiés : invisibles du public, ni inscription ni statistique */
    public const UNPUBLISHED_STATUSES = [self::DRAFT, self::PENDING_REVIEW, self::FAILED];

    /** Motifs de refus proposés à l'admin → libellé affiché dans l'app */
    public const REJECTION_REASONS = [
        'incomplete_info'      => 'Informations incomplètes',
        'inappropriate_poster' => 'Affiche inappropriée',
        'inconsistent_prizes'  => 'Frais ou récompenses incohérents',
        'duplicate'            => 'Doublon',
        'other'                => 'Autre',
    ];

    /** Suppression par un admin (brouillon ou en attente seulement), motif envoyé à l'organisateur */
    public const DELETION_REASONS = [
        'duplicate'     => 'Doublon',
        'fake'          => 'Maracana fictif ou trompeur',
        'inappropriate' => 'Contenu inapproprié',
        'test'          => 'Maracana de test',
        'other'         => 'Autre',
    ];

    /** Refus automatique, non compté dans les renvois */
    public const START_DATE_PASSED = 'start_date_passed';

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
        // Validation : écrits seulement par le serveur (jamais présents dans les règles des requêtes)
        'creation_key',
        'draft_touched_at',
        'draft_warning_sent_at',
        'submitted_at',
        'submissions_count',
    ];

    // Même valeur par défaut que la colonne, pour qu'elle soit connue avant tout rechargement depuis la base
    protected $attributes = [
        'matches_per_day' => 2,
        'has_third_place' => false,
        'submissions_count' => 0,
        'rejections_count' => 0,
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
        'draft_touched_at' => 'datetime',
        'draft_warning_sent_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'failed_at' => 'datetime',
        'submissions_count' => 'integer',
        'rejections_count' => 'integer',
        'rejection_step' => 'integer',
    ];

    // Suivi de la validation : renvoyé à l'organisateur seulement, dans `review` (voir organizerView)
    protected $hidden = [
        'hidden_reason',
        'created_at',
        'updated_at',
        'poster_image',
        'creation_key',
        'draft_touched_at',
        'draft_warning_sent_at',
        'submitted_at',
        'reviewed_at',
        'submissions_count',
        'rejections_count',
        'rejection_reason',
        'rejection_message',
        'rejection_step',
        'rejected_at',
        'failed_at',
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

    // ── Validation par l'admin ────────────────────────────────

    public static function reviewRequired(): bool
    {
        return (bool) config('competitions.review_required');
    }

    public function isPublished(): bool
    {
        return !in_array($this->status, self::UNPUBLISHED_STATUSES, true);
    }

    /** Étapes 2 (jours + créneaux) et 3 (1er et 2e prix) encore à remplir ; l'étape 1 existe dès la création */
    public function missingSteps(): array
    {
        $missing = [];

        $hasDays = $this->relationLoaded('days') ? $this->days->isNotEmpty() : $this->days()->exists();
        $hasSlots = $this->relationLoaded('timeSlots') ? $this->timeSlots->isNotEmpty() : $this->timeSlots()->exists();

        if (!$hasDays || !$hasSlots) {
            $missing[] = 2;
        }

        $ranks = collect($this->prizes)->where('type', 'rank')->pluck('rank')->map(fn ($rank) => (int) $rank);
        if (!$ranks->contains(1) || !$ranks->contains(2)) {
            $missing[] = 3;
        }

        return $missing;
    }

    /** Dernière étape complète, calculée d'après le contenu (null une fois publié) */
    public function completedStep(): ?int
    {
        if ($this->isPublished()) {
            return null;
        }

        $missing = $this->missingSteps();

        return $missing === [] ? 3 : $missing[0] - 1;
    }

    public function draftExpiresAt(): ?\Illuminate\Support\Carbon
    {
        if ($this->status !== self::DRAFT || !self::reviewRequired()) {
            return null;
        }

        return ($this->draft_touched_at ?? $this->updated_at ?? now())->copy()->addDays((int) config('competitions.draft_ttl_days'));
    }

    /** Réponse promise à l'organisateur : 24 h après l'envoi (null hors attente) */
    public function reviewDueAt(): ?\Illuminate\Support\Carbon
    {
        if ($this->status !== self::PENDING_REVIEW || $this->submitted_at === null) {
            return null;
        }

        return $this->submitted_at->copy()->addHours((int) config('competitions.review_hours'));
    }

    public function isReviewOverdue(): bool
    {
        // En retard dès l'heure promise atteinte (même règle que l'alerte de SystemHealth)
        return $this->reviewDueAt()?->lte(now()) ?? false;
    }

    /** Null avant le premier refus compté, puis 5, 4… 0 */
    public function resubmitsLeft(): ?int
    {
        if ($this->rejections_count === 0) {
            return null;
        }

        return max(0, (int) config('competitions.max_resubmits') + 1 - $this->rejections_count);
    }

    public static function rejectionLabel(?string $reason): ?string
    {
        return $reason === self::START_DATE_PASSED ? 'Date de début dépassée' : (self::REJECTION_REASONS[$reason] ?? $reason);
    }

    /** Réponses à l'organisateur : le Maracana + l'étape atteinte, l'expiration du brouillon et le suivi de la validation */
    public function organizerView(): array
    {
        $rejection = in_array($this->status, [self::DRAFT, self::FAILED], true) && $this->rejected_at ? [
            'reason'       => $this->rejection_reason,
            'reason_label' => self::rejectionLabel($this->rejection_reason),
            'message'      => $this->rejection_message,
            'step'         => $this->rejection_step,
            'rejected_at'  => $this->rejected_at?->toIso8601String(),
        ] : null;

        return $this->toArray() + [
            'completed_step'   => $this->completedStep(),
            'draft_expires_at' => $this->draftExpiresAt()?->toIso8601String(),
            'review' => [
                'submitted_at'      => $this->submitted_at?->toIso8601String(),
                'due_at'            => $this->reviewDueAt()?->toIso8601String(),
                'reviewed_at'       => $this->reviewed_at?->toIso8601String(),
                'submissions_count' => $this->submissions_count,
                'resubmits_left'    => $this->resubmitsLeft(),
                'max_resubmits'     => (int) config('competitions.max_resubmits'),
                'rejection'         => $rejection,
                'failed_at'         => $this->failed_at?->toIso8601String(),
            ],
        ];
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CompetitionReview::class)->latest('created_at');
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