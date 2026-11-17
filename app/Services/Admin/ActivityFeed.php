<?php

namespace App\Services\Admin;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\AdminAction;
use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\MatchCorrection;
use App\Models\Registration;
use App\Models\User;
use App\Support\MatchPresenter;
use Illuminate\Support\Collection;

/**
 * Derniers événements de l'application, construits à partir des tables existantes
 * (pas de table dédiée) : inscriptions, tournois, équipes inscrites, matchs, corrections, actions admin.
 */
class ActivityFeed
{
    /** @return Collection<int, array{at: \Carbon\CarbonInterface, icon: string, color: string, text: string, url: ?string}> */
    public function recent(int $limit = 30): Collection
    {
        $events = collect();

        foreach (User::where('role', '!=', 'admin')->latest()->take($limit)->get() as $user) {
            $events->push($this->event($user->created_at, 'heroicon-o-user-plus', 'success',
                "Nouvel utilisateur : {$user->name}" . ($user->phone ? " ({$user->phone})" : ''), UserResource::getUrl('view', ['record' => $user])));
        }

        foreach (Competition::with('organizer')->latest()->take($limit)->get() as $competition) {
            $events->push($this->event($competition->created_at, 'heroicon-o-trophy', 'primary',
                "Tournoi créé : {$competition->name} par " . ($competition->organizer?->name ?? '?'), CompetitionResource::getUrl('view', ['record' => $competition])));
        }

        foreach (Registration::with(['team', 'competition'])->latest()->take($limit)->get() as $registration) {
            $events->push($this->event($registration->created_at, 'heroicon-o-user-group', 'info',
                "Équipe inscrite : {$registration->team?->name} à {$registration->competition?->name}",
                $registration->competition ? CompetitionResource::getUrl('view', ['record' => $registration->competition]) : null));
        }

        foreach (GameMatch::with(['homeTeam', 'awayTeam', 'competition', 'goals'])->where('status', 'played')->latest('updated_at')->take($limit)->get() as $match) {
            $score = MatchPresenter::score($match);
            $events->push($this->event($match->updated_at, 'heroicon-o-flag', 'gray',
                "Match terminé : {$match->homeTeam?->name} {$score['home']}-{$score['away']} {$match->awayTeam?->name} ({$match->competition?->name})",
                $match->competition ? CompetitionResource::getUrl('view', ['record' => $match->competition]) : null));
        }

        foreach (MatchCorrection::with(['match.homeTeam', 'match.awayTeam', 'user'])->latest()->take($limit)->get() as $correction) {
            $events->push($this->event($correction->created_at, 'heroicon-o-pencil-square', 'warning',
                'Résultat corrigé par ' . ($correction->user?->name ?? '?') . " : {$correction->match?->homeTeam?->name} vs {$correction->match?->awayTeam?->name}", null));
        }

        foreach (AdminAction::with('admin')->latest()->take($limit)->get() as $action) {
            $events->push($this->event($action->created_at, 'heroicon-o-shield-check', 'danger',
                $action->label() . " : {$action->subject_label} (" . ($action->admin?->name ?? 'admin') . ')', null));
        }

        return $events->sortByDesc(fn (array $e) => $e['at']->getTimestamp())->take($limit)->values();
    }

    private function event($at, string $icon, string $color, string $text, ?string $url): array
    {
        return ['at' => $at, 'icon' => $icon, 'color' => $color, 'text' => $text, 'url' => $url];
    }
}
