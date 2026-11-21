<?php

namespace App\Filament\Resources\Teams\Widgets;

use App\Models\Player;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Meilleurs buteurs de l'équipe, tous tournois confondus (anciens joueurs compris) */
class TeamScorersTable extends TableWidget
{
    public ?Model $record = null;

    protected static ?string $heading = 'Meilleurs buteurs';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        return $table
            ->query(Player::withTrashed()->where('team_id', $this->record?->id)
                ->withCount(['goals as goals_count' => fn (Builder $q) => $q->where('own_goal', false)])
                ->whereHas('goals', fn (Builder $q) => $q->where('own_goal', false)))
            ->columns([
                TextColumn::make('rank')->label('#')->rowIndex(),
                TextColumn::make('full_name')->label('Joueur')->weight('bold')
                    ->description(fn (Player $record) => $record->trashed() ? 'Ancien joueur' : null),
                TextColumn::make('goals_count')->label('Buts')->weight('bold')->color('primary'),
            ])
            ->defaultSort('goals_count', 'desc')
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateHeading('Aucun but marqué');
    }
}
