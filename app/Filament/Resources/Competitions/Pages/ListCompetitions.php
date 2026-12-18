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
            // Envoyés pour validation : réponse promise sous 24 h, les plus anciens (les plus urgents) d'abord
            'to_review' => Tab::make('À valider')
                ->badge(SystemHealth::competitionsToReview()->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', \App\Models\Competition::PENDING_REVIEW)
                    ->reorder()->orderBy('submitted_at')),
            // Publiées sans validation, ni vérifiées ni masquées ; celles avec frais d'inscription d'abord
            'to_verify' => Tab::make('À vérifier')
                ->badge(SystemHealth::competitionsToVerify()->count() ?: null)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotIn('status', \App\Models\Competition::UNPUBLISHED_STATUSES)->where('is_verified', false)->whereNull('hidden_at')
                    ->reorder()->orderByDesc('registration_fee')->orderByDesc('created_at')),
            'hidden' => Tab::make('Masquées')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('hidden_at')),
        ];
    }
}
