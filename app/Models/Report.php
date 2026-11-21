<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Signalement d'un Maracana ou d'une équipe par un utilisateur de l'app */
class Report extends Model
{
    public const OPEN = 'open';
    public const RESOLVED = 'resolved';
    public const DISMISSED = 'dismissed';

    /** Motifs proposés dans l'app */
    public const REASONS = [
        'fake'          => 'Faux tournoi',
        'fraud'         => 'Arnaque / argent non rendu',
        'behaviour'     => 'Comportement',
        'inappropriate' => 'Contenu inapproprié',
        'other'         => 'Autre',
    ];

    protected $fillable = ['reporter_id', 'reportable_type', 'reportable_id', 'reason', 'message', 'status', 'handled_by', 'handled_at', 'resolution'];

    protected $casts = ['handled_at' => 'datetime'];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function reportable(): MorphTo
    {
        return $this->morphTo();
    }

    /** « Maracana · Faso Coupe », « Équipe · Les Lions » */
    public function targetLabel(): string
    {
        $target = $this->reportable;

        return match (true) {
            $target instanceof Competition => "Maracana · {$target->name}",
            $target instanceof Team        => "Équipe · {$target->name}",
            default                        => 'Élément supprimé',
        };
    }

    public function getNameAttribute(): string
    {
        return 'Signalement : ' . $this->targetLabel();
    }
}
