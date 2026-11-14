<?php

namespace App\Models;

use App\Support\PublicFile;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;

class Team extends Model
{
    use HasUuids, Notifiable;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'manager_id',
        'name',
        'logo',
    ];

    /**
     * URL complète du logo dans toutes les réponses (null si aucun logo).
     * La base garde le chemin relatif au disque public : le lire avec getRawOriginal('logo').
     */
    protected function logo(): Attribute
    {
        return Attribute::get(fn (?string $path) => PublicFile::url($path));
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** SMS de l'équipe ($team->notify(...)) : numéro de son manager */
    public function routeNotificationForAqilas(): ?string
    {
        return $this->manager?->phone;
    }

    public function players(): HasMany
    {
        return $this->hasMany(Player::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(\App\Models\Registration::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'group_team');
    }
}