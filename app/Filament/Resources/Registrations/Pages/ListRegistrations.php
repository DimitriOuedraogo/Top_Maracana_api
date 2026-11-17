<?php

namespace App\Filament\Resources\Registrations\Pages;

use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Registration;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListRegistrations extends ListRecords
{
    protected static string $resource = RegistrationResource::class;

    /** Demandes en attente depuis plus de N jours (config admin.stale_registration_days) */
    public static function stale(Builder $query): Builder
    {
        return $query->where('status', 'pending')->where('created_at', '<', now()->subDays((int) config('admin.stale_registration_days')));
    }

    public function getTabs(): array
    {
        $days = (int) config('admin.stale_registration_days');

        return [
            'all' => Tab::make('Toutes'),
            'pending' => Tab::make('En attente')
                ->badge(Registration::where('status', 'pending')->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'pending')),
            'stale' => Tab::make("En attente depuis plus de $days jours")
                ->badge(self::stale(Registration::query())->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => self::stale($query)->reorder('created_at')),
        ];
    }
}
