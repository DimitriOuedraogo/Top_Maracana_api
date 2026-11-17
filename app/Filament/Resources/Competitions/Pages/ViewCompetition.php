<?php

namespace App\Filament\Resources\Competitions\Pages;

use App\Filament\Resources\Competitions\CompetitionResource;
use App\Filament\Support\RunsAdminActions;
use App\Models\Competition;
use App\Services\Admin\AdminActionService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/** Fiche d'une compétition : vérifier, masquer, réafficher (actions tracées, organisateur prévenu du masquage) */
class ViewCompetition extends ViewRecord
{
    protected static string $resource = CompetitionResource::class;

    protected function getHeaderActions(): array
    {
        $service = app(AdminActionService::class);

        return [
            Action::make('verify')
                ->label('Vérifier')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (Competition $record) => !$record->is_verified)
                ->requiresConfirmation()
                ->modalDescription('Un badge « vérifié » s\'affichera sur ce tournoi dans l\'app.')
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->setCompetitionVerified($admin, $record, true), 'Compétition vérifiée.')),

            Action::make('unverify')
                ->label('Retirer la vérification')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('gray')
                ->visible(fn (Competition $record) => $record->is_verified)
                ->requiresConfirmation()
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->setCompetitionVerified($admin, $record, false), 'Vérification retirée.')),

            Action::make('hide')
                ->label('Masquer')
                ->icon(Heroicon::OutlinedEyeSlash)
                ->color('danger')
                ->visible(fn (Competition $record) => $record->hidden_at === null)
                ->modalDescription('Le tournoi disparaît de la liste publique ; seul son organisateur le voit encore. Il est prévenu avec le motif.')
                ->schema([TextInput::make('reason')->label('Motif (envoyé à l\'organisateur)')->required()->maxLength(255)])
                ->action(fn (Action $action, Competition $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $service->hideCompetition($admin, $record, $data['reason']), 'Compétition masquée.')),

            Action::make('unhide')
                ->label('Réafficher')
                ->icon(Heroicon::OutlinedEye)
                ->color('success')
                ->visible(fn (Competition $record) => $record->hidden_at !== null)
                ->requiresConfirmation()
                ->action(fn (Action $action, Competition $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->unhideCompetition($admin, $record), 'Compétition de nouveau visible.')),
        ];
    }
}
