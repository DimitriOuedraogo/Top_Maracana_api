<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Registration extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    /** Motifs de refus proposés à l'organisateur : code => libellé */
    public const REJECTION_REASONS = [
        'incomplete_team'    => 'Équipe incomplète',
        'missing_goalkeeper' => 'Gardien manquant',
        'age_not_compliant'  => 'Âge des joueurs non conforme',
        'competition_full'   => 'Tournoi complet',
        'other'              => 'Autre motif',
    ];

    protected $fillable = [
        'competition_id',
        'team_id',
        'status',
        'rejection_reason',
        'rejection_message',
        'rejected_at',
        'payment_status',
        'receipt_file',
    ];

    protected $casts = [
        'rejected_at' => 'datetime',
    ];

    // Exposés via l'objet "rejection"
    protected $hidden = [
        'rejection_reason',
        'rejection_message',
        'rejected_at',
    ];

    protected $appends = ['rejection'];

    /**
     * Motif du refus en cours : { reason, reason_label, message, rejected_at },
     * ou null si l'inscription n'est pas refusée.
     */
    protected function rejection(): Attribute
    {
        return Attribute::get(fn () => $this->status !== 'rejected' ? null : [
            'reason'       => $this->rejection_reason,
            'reason_label' => self::REJECTION_REASONS[$this->rejection_reason] ?? null,
            'message'      => $this->rejection_message,
            'rejected_at'  => $this->rejected_at ? $this->serializeDate($this->rejected_at) : null,
        ]);
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** Sélection pour ce Maracana, figée : un joueur retiré ensuite de l'effectif y reste */
    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'registration_players')
                    ->withTrashed()
                    ->withTimestamps();
    }
}
