<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Journal des actions faites depuis le tableau de bord admin : qui, quoi, sur quel élément, quand.
 * Lecture seule : une ligne n'est jamais modifiée ni supprimée depuis le tableau de bord.
 */
class AdminAction extends Model
{
    /** Libellés affichés dans le journal */
    public const LABELS = [
        'user_warned'            => 'Avertissement',
        'user_blocked'           => 'Compte suspendu',
        'user_unblocked'         => 'Suspension levée',
        'user_pin_unlocked'      => 'Code secret débloqué',
        'user_devices_revoked'   => 'Téléphones révoqués',
        'user_phone_changed'     => 'Numéro corrigé',
        'user_sms_counter_reset' => 'Compteur SMS remis à zéro',
        'admin_created'          => 'Admin créé',
        'admin_disabled'         => 'Admin désactivé',
        'admin_enabled'          => 'Admin réactivé',
        'admin_password_reset'   => 'Mot de passe d\'admin changé',
        'admin_deleted'          => 'Admin supprimé',
        'competition_approved'   => 'Maracana approuvé',
        'competition_rejected'   => 'Maracana refusé',
        'competition_failed'     => 'Maracana échoué (refusé trop de fois)',
        'competition_deleted'    => 'Maracana supprimé',
        'competition_verified'   => 'Compétition vérifiée',
        'competition_unverified' => 'Vérification retirée',
        'competition_hidden'     => 'Compétition masquée',
        'competition_unhidden'   => 'Compétition réaffichée',
        'competition_suspended'  => 'Maracana suspendu',
        'competition_resumed'    => 'Maracana repris',
        'competition_messaged'   => 'Message aux participants',
        'match_postponed'        => 'Match reporté',
        'match_rescheduled'      => 'Match reprogrammé',
        'match_forfeit'          => 'Forfait',
        'match_cancelled'        => 'Match annulé',
        'report_resolved'        => 'Signalement traité',
        'report_dismissed'       => 'Signalement rejeté',
        'job_retried'            => 'Tâche relancée',
        'job_deleted'            => 'Tâche supprimée',
    ];

    protected $fillable = ['admin_id', 'action', 'subject_type', 'subject_id', 'subject_label', 'details', 'ip'];

    protected $casts = ['details' => 'array'];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }
}
