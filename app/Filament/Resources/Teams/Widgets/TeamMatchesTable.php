<?php

namespace App\Filament\Resources\Teams\Widgets;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Resources\Competitions\Tables\CompetitionsTable;
use App\Filament\Support\Ui;
use App\Models\GameMatch;
use App\Services\Admin\TeamStats;
use App\Support\MatchPresenter;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Matchs de l'équipe : à venir et joués (filtre), du plus récent au plus ancien */
class TeamMatchesTable extends TableWidget
{
    public ?Model $record = null;

    protected static ?string $heading = 'Matchs';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        $teamId = $this->record?->id;

        return $table
            ->query(TeamStats::matches($this->record)->with(['homeTeam', 'awayTeam', 'competition', 'goals', 'result']))
            ->columns([
                TextColumn::make('match_date')->label('Date')->date('d/m/Y')->placeholder('À fixer')
                    ->description(fn (GameMatch $record) => $record->match_time ? substr((string) $record->match_time, 0, 5) : null),
                TextColumn::make('competition.name')->label('Maracana')
                    ->url(fn (GameMatch $record) => CompetitionResource::getUrl('view', ['record' => $record->competition_id])),
                TextColumn::make('round_type')->label('Tour')->formatStateUsing(fn (string $state) => CompetitionsTable::ROUNDS[$state] ?? $state),
                TextColumn::make('opponent')->label('Adversaire')->weight('bold')
                    ->state(fn (GameMatch $record) => ($record->home_team_id === $teamId ? $record->awayTeam : $record->homeTeam)?->name),
                TextColumn::make('score')->label('Score')->weight('bold')
                    ->state(function (GameMatch $record) use ($teamId) {
                        if (!in_array($record->status, ['ongoing', 'played'], true)) {
                            return '—';
                        }
                        $s = MatchPresenter::score($record);
                        [$for, $against] = $record->home_team_id === $teamId ? [$s['home'], $s['away']] : [$s['away'], $s['home']];

                        return "$for - $against";
                    })
                    ->color(function (GameMatch $record) use ($teamId) {
                        if ($record->status !== 'played') {
                            return null;
                        }
                        $s = MatchPresenter::score($record);
                        $diff = $record->home_team_id === $teamId ? $s['home'] - $s['away'] : $s['away'] - $s['home'];

                        return $diff > 0 ? 'success' : ($diff < 0 ? 'danger' : 'gray');
                    }),
                TextColumn::make('status')->label('Statut')->html()->state(fn (GameMatch $record) => Ui::matchStatus($record)),
            ])
            ->defaultSort('match_date', 'desc')
            ->filters([
                SelectFilter::make('when')->label('Matchs')
                    ->options(['upcoming' => 'À venir', 'played' => 'Joués'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'upcoming' => $query->whereIn('status', ['scheduled', 'ongoing', 'postponed']),
                        'played'   => $query->where('status', 'played'),
                        default    => $query,
                    }),
            ])
            ->emptyStateHeading('Aucun match');
    }
}
