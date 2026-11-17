<?php

namespace App\Filament\Widgets\Health;

use App\Filament\Support\RunsAdminActions;
use App\Models\FailedJob;
use App\Services\Admin\AdminActionService;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Tâches en échec : relancer (sauf SMS de code) ou supprimer, actions tracées */
class FailedJobsTable extends TableWidget
{
    protected static ?string $heading = 'Tâches en échec';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isDiscovered = false;

    public function table(Table $table): Table
    {
        $service = app(AdminActionService::class);

        return $table
            ->query(FailedJob::query())
            ->defaultSort('failed_at', 'desc')
            ->emptyStateHeading('Aucune tâche en échec')
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->columns([
                TextColumn::make('failed_at')->label('Échec le')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('job')->label('Tâche')->badge()->state(fn (FailedJob $record) => $record->jobLabel()),
                TextColumn::make('error')->label('Erreur')->state(fn (FailedJob $record) => $record->errorSummary())->limit(90)
                    ->tooltip(fn (FailedJob $record) => $record->errorSummary())->wrap(),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label('Relancer')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (FailedJob $record) => $record->isRetryable())
                    ->requiresConfirmation()
                    ->modalDescription('La tâche est remise dans la file d\'attente. Si elle envoie des SMS, ils seront de nouveau facturés.')
                    ->action(fn (Action $action, FailedJob $record) => RunsAdminActions::run($action,
                        fn ($admin) => $service->retryFailedJob($admin, $record), 'Tâche remise dans la file d\'attente.')),
                Action::make('delete')
                    ->label('Supprimer')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (Action $action, FailedJob $record) => RunsAdminActions::run($action,
                        fn ($admin) => $service->deleteFailedJob($admin, $record), 'Tâche supprimée.')),
            ]);
    }
}
