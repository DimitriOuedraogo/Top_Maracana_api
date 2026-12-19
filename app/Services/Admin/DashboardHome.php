<?php

namespace App\Services\Admin;

use App\Filament\Resources\Matches\MatchResource;
use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Reports\ReportResource;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Accueil du tableau de bord, sur le modèle de l'accueil de l'app : salutation, deux tuiles d'action,
 * quelques chiffres, puis la liste des Maracanas à valider (les plus urgents d'abord) et les alertes.
 */
class DashboardHome
{
    public const TO_REVIEW_LIMIT = 8;

    public function __construct(
        private SystemHealth $health
    ) {
    }

    public function build(User $admin): array
    {
        $toReview = SystemHealth::competitionsToReview()->count();

        return [
            'greeting'  => self::greeting(now()),
            'name'      => $admin->name,
            'initial'   => mb_strtoupper(mb_substr(trim((string) $admin->name) ?: 'A', 0, 1)),
            'role'      => $admin->adminRoleLabel(),
            'tiles'     => [
                ['label' => 'Maracanas à valider', 'count' => $toReview, 'icon' => 'mrc-attente', 'primary' => true,
                    'url' => CompetitionResource::getUrl('index', ['tab' => 'to_review'])],
                ['label' => 'Matchs du jour', 'count' => GameMatch::whereDate('match_date', today(config('matches.timezone')))->count(), 'icon' => 'mrc-calendrier', 'primary' => false,
                    'url' => MatchResource::getUrl('index', ['tab' => 'today'])],
            ],
            'figures'   => [
                ['label' => 'Inscriptions ouvertes', 'value' => Competition::whereIn('status', ['registration_open', 'full'])->count(), 'icon' => 'mrc-inscriptions',
                    'url' => CompetitionResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'registration_open']]])],
                ['label' => 'En cours', 'value' => Competition::where('status', 'ongoing')->count(), 'icon' => 'mrc-ballon',
                    'url' => CompetitionResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'ongoing']]])],
                ['label' => 'Brouillons', 'value' => Competition::where('status', Competition::DRAFT)->count(), 'icon' => 'mrc-notes',
                    'url' => CompetitionResource::getUrl('index', ['tableFilters' => ['status' => ['value' => Competition::DRAFT]]])],
                ['label' => 'Signalements', 'value' => Report::where('status', Report::OPEN)->count(), 'icon' => 'mrc-signaler',
                    'url' => ReportResource::getUrl()],
            ],
            'to_review' => $this->toReview(),
            'to_review_count' => $toReview,
            'to_review_url'   => CompetitionResource::getUrl('index', ['tab' => 'to_review']),
            // La validation a sa propre liste : le bandeau ne garde que le reste
            'alerts'    => array_values(array_filter(
                $this->health->alerts(system: $admin->isPrincipalAdmin()),
                fn (array $alert) => !in_array($alert['key'] ?? null, ['to_review', 'review_overdue'], true)
            )),
        ];
    }

    /** « Bonjour » de 5 h à 17 h 59, « Bonsoir » sinon (comme l'app) */
    public static function greeting(\Carbon\CarbonInterface $at): string
    {
        return $at->hour >= 5 && $at->hour < 18 ? 'Bonjour' : 'Bonsoir';
    }

    /** Envoyés depuis le plus longtemps en premier : ce sont les plus proches de l'échéance */
    private function toReview(): array
    {
        return SystemHealth::competitionsToReview()->with('organizer')->orderBy('submitted_at')->limit(self::TO_REVIEW_LIMIT)->get()
            ->map(fn (Competition $c) => [
                'name'      => $c->name,
                'poster'    => $c->poster_url,
                'details'   => collect([$c->organizer?->name, $c->location, $c->start_date ? 'début le ' . $c->start_date->format('d/m') : null])->filter()->implode(' · '),
                'due'       => $c->reviewDueAt()?->format('d/m à H:i'),
                'late'      => $c->isReviewOverdue(),
                'resubmit'  => $c->rejections_count > 0,
                'url'       => CompetitionResource::getUrl('view', ['record' => $c]),
            ])->all();
    }
}
