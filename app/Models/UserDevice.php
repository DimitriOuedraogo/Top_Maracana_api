<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Téléphone sur lequel un compte s'est connecté. Le jeton n'est jamais stocké en clair.
 * L'empreinte (connexion et confirmation des actions) n'y est permise qu'une fois activée
 * avec le code secret (biometric_enabled_at).
 */
class UserDevice extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'biometric_enabled_at',
        'last_used_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'biometric_enabled_at' => 'datetime',
        'last_used_at'         => 'datetime',
        'revoked_at'           => 'datetime',
    ];

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Appareil actif correspondant au jeton (null si inconnu ou révoqué) */
    public static function findActive(?string $token): ?self
    {
        if ($token === null || $token === '') {
            return null;
        }

        return self::where('token_hash', self::hashToken($token))->whereNull('revoked_at')->first();
    }

    public function hasBiometric(): bool
    {
        return $this->biometric_enabled_at !== null;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
