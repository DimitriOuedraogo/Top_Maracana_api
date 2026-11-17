<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tâche de la file d'attente en échec (table failed_jobs de Laravel), pour la page « Santé du système ».
 */
class FailedJob extends Model
{
    protected $table = 'failed_jobs';

    public $timestamps = false;

    protected $casts = ['failed_at' => 'datetime'];

    /** Libellés des tâches de l'application */
    public const JOB_LABELS = [
        \App\Jobs\SendSms::class                   => 'SMS de code',
        \App\Jobs\SendAqilasSms::class             => 'SMS',
        \App\Jobs\NotifyMatchCaptains::class       => 'Notification de résultat',
        \App\Jobs\NotifyMatchReminder::class       => 'Rappel de match',
        \App\Jobs\NotifyCompetitionLaunched::class => 'Lancement de tournoi',
        \App\Jobs\NotifyKnockoutStarted::class     => 'Phase finale',
        \App\Jobs\NotifyCompetitionFinished::class => 'Fin de tournoi',
    ];

    /** Classe de la tâche (« App\Jobs\SendSms ») */
    public function jobClass(): string
    {
        return (string) (json_decode($this->payload, true)['displayName'] ?? 'Inconnue');
    }

    public function jobLabel(): string
    {
        return self::JOB_LABELS[$this->jobClass()] ?? class_basename($this->jobClass());
    }

    /** Première ligne de l'erreur */
    public function errorSummary(): string
    {
        return strtok((string) $this->exception, "\n") ?: '';
    }

    /** Un code SMS expire après 15 minutes et chaque envoi est payé : jamais relancé depuis le tableau de bord */
    public function isRetryable(): bool
    {
        return $this->jobClass() !== \App\Jobs\SendSms::class;
    }

    /** Nom lisible pour le journal des actions admin */
    public function getNameAttribute(): string
    {
        return $this->jobLabel() . ' (' . $this->failed_at?->format('d/m H:i') . ')';
    }
}
