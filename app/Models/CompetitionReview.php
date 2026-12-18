<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Décision sur un Maracana envoyé pour validation (historique) : approuvé, refusé, échoué.
 * admin_id null : refus automatique (date de début dépassée).
 */
class CompetitionReview extends Model
{
    use HasUuids;

    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const FAILED = 'failed';

    public const UPDATED_AT = null;

    protected $fillable = ['competition_id', 'admin_id', 'decision', 'reason', 'message', 'step'];

    protected $casts = ['step' => 'integer'];

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
