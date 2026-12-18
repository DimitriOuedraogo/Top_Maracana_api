<?php

namespace App\Services\Admin;

use App\Models\Competition;
use App\Models\MatchCorrection;
use App\Models\Registration;
use App\Models\User;
use App\Models\UserSanction;

/**
 * Indice de confiance d'un organisateur : ce qu'il a mené à bien, ce qu'il a laissé en plan.
 * Aide à décider quels tournois vérifier.
 */
class OrganizerStats
{
    /** Tournoi « abandonné » : inscriptions encore ouvertes N jours après la date de début prévue */
    private const ABANDONED_AFTER_DAYS = 30;

    /**
     * @return array{total: int, finished: int, ongoing: int, abandoned: int, corrections_30d: int, stale_registrations: int,
     *               sanctions: int, level: string, label: string}
     *         level : good, watch, risk
     */
    public function summary(User $organizer): array
    {
        $competitions = Competition::where('organizer_id', $organizer->id);
        $ids = (clone $competitions)->pluck('id');

        $stats = [
            'total'               => (clone $competitions)->whereNotIn('status', Competition::UNPUBLISHED_STATUSES)->count(),
            'finished'            => (clone $competitions)->where('status', 'finished')->count(),
            'ongoing'             => (clone $competitions)->where('status', 'ongoing')->count(),
            'abandoned'           => (clone $competitions)->whereIn('status', ['registration_open', 'full'])
                ->where('start_date', '<', now()->subDays(self::ABANDONED_AFTER_DAYS))->count(),
            'corrections_30d'     => MatchCorrection::where('user_id', $organizer->id)->where('created_at', '>=', now()->subDays(30))->count(),
            'stale_registrations' => Registration::whereIn('competition_id', $ids)->where('status', 'pending')
                ->where('created_at', '<', now()->subDays((int) config('admin.stale_registration_days')))->count(),
            'sanctions'           => UserSanction::where('user_id', $organizer->id)->count(),
            'reports'             => \App\Models\Report::where('reportable_type', (new Competition())->getMorphClass())->whereIn('reportable_id', $ids)->count(),
        ];

        $warnings = ($stats['abandoned'] > 0) + ($stats['corrections_30d'] >= 5) + ($stats['stale_registrations'] > 0) + ($stats['sanctions'] > 0) + ($stats['reports'] > 0);
        [$level, $label] = match (true) {
            $stats['sanctions'] > 0 || $warnings >= 2 => ['risk', 'À surveiller de près'],
            $warnings === 1 || $stats['finished'] === 0 => ['watch', $stats['finished'] === 0 ? 'Nouveau : aucun tournoi terminé' : 'À surveiller'],
            default => ['good', 'Fiable'],
        };

        return $stats + ['level' => $level, 'label' => $label];
    }
}
