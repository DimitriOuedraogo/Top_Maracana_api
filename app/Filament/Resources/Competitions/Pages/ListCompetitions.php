<?php

namespace App\Filament\Resources\Competitions\Pages;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Services\Admin\SystemHealth;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCompetitions extends ListRecords
{
    protected static string $resource = CompetitionResource::class;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('Toutes'),
            // Publiées, ni vérifiées ni masquées ; celles avec frais d'inscription d'abord
            'to_verify' => Tab::make('À vérifier')
                ->badge(SystemHealth::competitionsToVerify()->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', '!=', 'draft')->where('is_verified', false)->whereNull('hidden_at')
                    ->reorder()->orderByDesc('registration_fee')->orderByDesc('created_at')),
            'hidden' => Tab::make('Masquées')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('hidden_at')),
        ];
    }
}
