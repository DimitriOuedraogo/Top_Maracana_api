<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\RunsAdminActions;
use App\Models\User;
use App\Services\Admin\AdminActionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * Fiche d'un utilisateur et actions de support. Chaque action demande confirmation et est tracée.
 */
class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        $service = app(AdminActionService::class);

        return [
            Action::make('block')
                ->label('Bloquer')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (User $record) => !$record->isBlocked() && !$record->is(RunsAdminActions::admin()))
                ->modalDescription('Le compte ne pourra plus se connecter, et ses sessions en cours seront refusées.')
                ->schema([TextInput::make('reason')->label('Motif')->required()->maxLength(255)])
                ->action(fn (Action $action, User $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $service->blockUser($admin, $record, $data['reason']), 'Compte bloqué.')),

            Action::make('unblock')
                ->label('Débloquer')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (User $record) => $record->isBlocked())
                ->requiresConfirmation()
                ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->unblockUser($admin, $record), 'Compte débloqué.')),

            ActionGroup::make([
                Action::make('unlockPin')
                    ->label('Débloquer le code secret')
                    ->icon(Heroicon::OutlinedLockOpen)
                    ->visible(fn (User $record) => $record->pin_failed_attempts > 0 || $record->pin_locked_until?->isFuture())
                    ->requiresConfirmation()
                    ->modalDescription('Remet à zéro les erreurs de code secret et lève le blocage de 15 minutes.')
                    ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                        fn ($admin) => $service->unlockPin($admin, $record), 'Code secret débloqué.')),

                Action::make('revokeDevices')
                    ->label('Révoquer les téléphones')
                    ->icon(Heroicon::OutlinedDevicePhoneMobile)
                    ->requiresConfirmation()
                    ->modalDescription('Le prochain téléphone utilisé devra être vérifié par SMS (connexion par empreinte désactivée).')
                    ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                        fn ($admin) => $service->revokeDevices($admin, $record), 'Téléphones révoqués.')),

                Action::make('changePhone')
                    ->label('Corriger le numéro')
                    ->icon(Heroicon::OutlinedPhone)
                    ->modalDescription('Le nouveau numéro est considéré comme vérifié : aucun SMS n\'est envoyé.')
                    ->schema([TextInput::make('phone')->label('Nouveau numéro')->placeholder('70 12 34 56')->required()])
                    ->action(fn (Action $action, User $record, array $data) => RunsAdminActions::run($action,
                        fn ($admin) => $service->changePhone($admin, $record, $data['phone']), 'Numéro corrigé.')),

                Action::make('resetSmsCounter')
                    ->label('Remettre à zéro le compteur SMS')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (User $record) => filled($record->phone))
                    ->requiresConfirmation()
                    ->modalDescription('Supprime les demandes de SMS des dernières 24 h pour ce numéro. Le crédit consommé ne change pas.')
                    ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                        fn ($admin) => $service->resetSmsCounter($admin, $record), 'Compteur SMS remis à zéro.')),
            ])->label('Support')->icon(Heroicon::OutlinedWrenchScrewdriver)->button(),
        ];
    }
}
