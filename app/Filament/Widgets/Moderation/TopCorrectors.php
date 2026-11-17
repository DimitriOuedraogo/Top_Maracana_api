<?php

namespace App\Filament\Widgets\Moderation;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Organisateurs qui ont le plus corrigé de résultats sur 30 jours */
class TopCorrectors extends TableWidget
{
    protected static ?string $heading = 'Organisateurs avec le plus de corrections (30 jours)';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        $recent = fn (Builder $q) => $q->where('created_at', '>=', now()->subDays(30));
        // Les scores sont des colonnes json : PostgreSQL ne les compare qu'en jsonb
        $scoreChanged = fn (Builder $q) => DB::getDriverName() === 'pgsql'
            ? $q->whereRaw('score_before::jsonb IS DISTINCT FROM score_after::jsonb')
            : $q->whereColumn('score_before', '!=', 'score_after');

        return $table
            ->query(User::query()->whereHas('corrections', $recent)->withCount([
                'corrections as corrections_30d' => $recent,
                'corrections as score_changes_30d' => fn (Builder $q) => $scoreChanged($recent($q)),
            ]))
            ->defaultSort('corrections_30d', 'desc')
            ->paginated([5, 10])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('Aucune correction ces 30 derniers jours')
            ->columns([
                TextColumn::make('name')->label('Organisateur')->description(fn (User $record) => $record->phone),
                TextColumn::make('corrections_30d')->label('Corrections'),
                TextColumn::make('score_changes_30d')->label('Dont score modifié')->color('danger'),
            ])
            ->recordUrl(fn (User $record) => UserResource::getUrl('view', ['record' => $record]));
    }
}
