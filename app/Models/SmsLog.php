<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * SMS transmis à l'agrégateur, avec son coût et son statut de remise.
 * Le texte des codes de vérification est masqué : le code ne doit jamais être stocké en clair.
 */
class SmsLog extends Model
{
    public const QUEUED = 'queued';
    public const PENDING = 'pending';
    public const DELIVERED = 'delivered';
    public const FAILED = 'failed';

    protected $fillable = [
        'provider', 'type', 'bulk_id', 'recipient', 'text', 'segments', 'cost', 'currency',
        'status', 'provider_status', 'response', 'error', 'sent_at', 'delivered_at',
    ];

    protected $casts = [
        'response'     => 'array',
        'cost'         => 'decimal:2',
        'sent_at'      => 'datetime',
        'delivered_at' => 'datetime',
    ];

    /** Match, équipe… concerné par le SMS (facultatif) */
    public function smsable(): MorphTo
    {
        return $this->morphTo();
    }

    /** « votre code est 528018 » → « votre code est •••••• » */
    public static function maskCodes(string $text): string
    {
        return preg_replace('/\b\d{6}\b/', '••••••', $text);
    }

    /** Statut AQILAS → statut interne (les statuts inconnus restent en attente, le brut est gardé) */
    public static function statusFromProvider(string $providerStatus): string
    {
        $status = strtoupper($providerStatus);

        return match (true) {
            $status === 'DELIVERY_SUCCESS' || str_contains($status, 'DELIVERED') => self::DELIVERED,
            (bool) preg_match('/FAIL|ERROR|REJECT|EXPIRED|UNDELIV|INVALID|BLACKLIST/', $status) => self::FAILED,
            default => self::PENDING,
        };
    }
}
