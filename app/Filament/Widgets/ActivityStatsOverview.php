<?php

namespace App\Filament\Widgets;

use App\Models\Competition;
use App\Models\GameMatch;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Vue d'ensemble : utilisateurs, tournois, matchs du jour */
class ActivityStatsOverview extends StatsOverviewWidget
{
    protected ?string $pollingInterval = '30s';

    protected static ?int $sort = 1;

    protected ?string $heading = 'Activité';

    protected function getStats(): array
    {
        $users = User::where('role', '!=', 'admin');
        $newThisWeek = (clone $users)->where('created_at', '>=', now()->subDays(7))->count();

        return [
            Stat::make('Utilisateurs', (clone $users)->count())
                ->description("+$newThisWeek ces 7 derniers jours")
                ->descriptionIcon('heroicon-m-arrow-trending-up')
                ->color('success'),
            Stat::make('Tournois en cours', Competition::where('status', 'ongoing')->count())
                ->description(Competition::where('status', 'registration_open')->count() . ' en inscription'),
            Stat::make('Matchs aujourd\'hui', GameMatch::whereDate('match_date', today())->count())
                ->description(GameMatch::where('status', 'ongoing')->count() . ' en cours'),
            // Suspensions en cours seulement : une suspension temporaire terminée ne compte plus
            Stat::make('Comptes suspendus', User::whereNotNull('blocked_at')
                ->where(fn ($query) => $query->whereNull('blocked_until')->orWhere('blocked_until', '>', now()))->count())
                ->color('gray'),
        ];
    }
}
