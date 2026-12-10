<?php

namespace App\Filament\Support;

use App\Models\User;
use App\Services\Admin\AdminActionService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;

/**
 * Actions sur un compte, partagées par les fiches « Tous les comptes » et « Organisateurs » :
 * sanctions graduées (avertir, suspendre, lever) et support (code secret, téléphones, numéro, SMS).
 */
final class UserSupportActions
{
    /** Durées proposées pour une suspension (« permanent » = définitive) */
    public const DURATIONS = [
        '1'         => '1 jour',
        '3'         => '3 jours',
        '7'         => '7 jours',
        '30'        => '30 jours',
        'permanent' => 'Définitive',
    ];

    public static function make(): array
    {
        $service = app(AdminActionService::class);

        return [
            Action::make('warn')
                ->label('Avertir')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->visible(fn (User $record) => !$record->is(RunsAdminActions::admin()))
                ->modalDescription('L\'utilisateur reçoit une notification avec le motif. L\'avertissement reste dans son historique.')
                ->schema([TextInput::make('reason')->label('Motif (envoyé à l\'utilisateur)')->required()->maxLength(255)])
                ->action(fn (Action $action, User $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $service->warnUser($admin, $record, $data['reason']), 'Avertissement envoyé.')),

            Action::make('suspend')
                ->label('Suspendre')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                ->visible(fn (User $record) => !$record->isBlocked() && !$record->is(RunsAdminActions::admin()))
                ->modalDescription('Le compte ne pourra plus se connecter, et ses sessions en cours seront refusées. Une suspension temporaire est levée automatiquement à son échéance.')
                ->schema([
                    TextInput::make('reason')->label('Motif')->required()->maxLength(255),
                    Select::make('duration')->label('Durée')->options(self::DURATIONS)->default('7')->required()->native(false),
                ])
                ->action(fn (Action $action, User $record, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => $service->suspendUser($admin, $record, $data['reason'],
                        $data['duration'] === 'permanent' ? null : now()->addDays((int) $data['duration'])),
                    'Compte suspendu.')),

            Action::make('unblock')
                ->label('Lever la suspension')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (User $record) => $record->isBlocked())
                ->requiresConfirmation()
                ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                    fn ($admin) => $service->unblockUser($admin, $record), 'Suspension levée.')),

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
                    ->modalDescription('L\'empreinte ne fonctionne plus sur aucun de ses téléphones : il se reconnecte avec son code secret et la réactive s\'il le souhaite.')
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
