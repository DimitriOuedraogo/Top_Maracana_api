<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal des demandes de SMS, base des limites (délai, 3 par jour, par IP, plafond global).
 * status : sent (mis en file d'attente) ou skipped (numéro sans compte : compté, rien d'envoyé).
 * Le texte n'est pas conservé : il contient le code.
 */
class SmsMessage extends Model
{
    public const SENT = 'sent';
    public const SKIPPED = 'skipped';

    protected $fillable = ['phone', 'purpose', 'status', 'ip', 'user_id'];
}
