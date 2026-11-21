<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Sanction d'un compte : avertissement, suspension temporaire ou définitive (historique, jamais supprimé) */
class UserSanction extends Model
{
    public const WARNING = 'warning';
    public const TEMPORARY = 'temporary';
    public const PERMANENT = 'permanent';

    public const LABELS = [
        self::WARNING   => 'Avertissement',
        self::TEMPORARY => 'Suspension temporaire',
        self::PERMANENT => 'Suspension définitive',
    ];

    protected $fillable = ['user_id', 'admin_id', 'type', 'reason', 'ends_at', 'lifted_at', 'lifted_by'];

    protected $casts = ['ends_at' => 'datetime', 'lifted_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /** « En cours », « Terminée le … », « Levée le … » */
    public function state(): string
    {
        return match (true) {
            $this->type === self::WARNING                    => 'Notifié',
            $this->lifted_at !== null                        => 'Levée le ' . $this->lifted_at->format('d/m/Y H:i'),
            $this->ends_at !== null && $this->ends_at->isPast() => 'Terminée le ' . $this->ends_at->format('d/m/Y H:i'),
            default                                          => 'En cours',
        };
    }
}
