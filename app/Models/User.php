<?php

namespace App\Models;

use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use App\Models\Team;
use App\Models\AppNotification;
use Illuminate\Database\Eloquent\Relations\HasMany;


class User extends Authenticatable implements JWTSubject, FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    use Notifiable;
    use HasUuids;
    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'email_verified_at',
        'password_reset_code',
        'password_reset_expires_at',
        'fcm_token',
    ];

    protected $hidden = [
        'password',
        'phone_verification_code',
        'password_reset_code',
        'pin_hash',
        'pin_reset_code',
        'device_code',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'blocked_at' => 'datetime',
        'blocked_until' => 'datetime',
        'phone_verification_expires_at' => 'datetime',
        'password_reset_expires_at' => 'datetime',
        'pin_locked_until' => 'datetime',
        'pin_reset_expires_at' => 'datetime',
        'must_change_pin' => 'boolean',
        'device_code_expires_at' => 'datetime',
        'device_code_sent_at' => 'datetime',
    ];

    // -----------------------------------------------
    // JWT required methods
    // -----------------------------------------------

    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims(): array
    {
        return [
            'role' => $this->role,
        ];
    }

    // -----------------------------------------------
    // Helper methods
    // -----------------------------------------------

    /** SMS d'un utilisateur ($user->notify(...)) */
    public function routeNotificationForAqilas(): ?string
    {
        return $this->phone;
    }

    public function devices(): HasMany
    {
        return $this->hasMany(UserDevice::class);
    }

    public function hasPin(): bool
    {
        return $this->pin_hash !== null;
    }

    /** Tableau de bord /admin : comptes admin avec e-mail, non bloqués (connexion e-mail + mot de passe + Google Authenticator) */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isAdmin() && !$this->isBlocked() && filled($this->email) && filled($this->password);
    }

    /** Suspendu : définitivement, ou temporairement tant que l'échéance n'est pas passée (levée automatique) */
    public function isBlocked(): bool
    {
        return $this->blocked_at !== null && ($this->blocked_until === null || $this->blocked_until->isFuture());
    }

    public function sanctions(): HasMany
    {
        return $this->hasMany(UserSanction::class)->latest();
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isOrganizer(): bool
    {
        return $this->role === 'organizer';
    }

    public function isTeamManager(): bool
    {
        return $this->role === 'team_manager';
    }

    public function hasVerifiedPhone(): bool
    {
        return !is_null($this->phone_verified_at);
    }

    /** Compétitions dont il est l'organisateur */
    public function organizedCompetitions(): HasMany
    {
        return $this->hasMany(Competition::class, 'organizer_id');
    }

    /** Corrections de résultats qu'il a faites */
    public function corrections(): HasMany
    {
        return $this->hasMany(MatchCorrection::class);
    }

    /** SMS transmis à son numéro */
    public function smsLogs(): HasMany
    {
        return $this->hasMany(SmsLog::class, 'recipient', 'phone');
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class, 'manager_id');
    }

    public function inAppNotifications(): HasMany
    {
        return $this->hasMany(AppNotification::class);
    }
}