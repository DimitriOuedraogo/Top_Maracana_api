<?php

namespace App\Filament\Resources\Admins\Pages;

use App\Filament\Resources\Admins\AdminResource;
use App\Filament\Support\RunsAdminActions;
use App\Models\User;
use App\Services\Admin\AdminAccountService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAdmins extends ListRecords
{
    protected static string $resource = AdminResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('Ajouter un administrateur')
                ->icon(Heroicon::OutlinedUserPlus)
                ->modalDescription('Il se connecte avec cet e-mail et ce mot de passe' . (config('admin.mfa') ? ', puis configure Google Authenticator.' : '.') . ' Communique-lui le mot de passe de vive voix.')
                ->schema([
                    TextInput::make('name')->label('Nom')->required()->maxLength(255),
                    TextInput::make('email')->label('E-mail')->email()->required()->maxLength(255),
                    AdminResource::passwordField(),
                    Select::make('admin_role')->label('Rôle')->options(User::ADMIN_ROLES)
                        ->default(User::ADMIN_COMPETITIONS)->required()->native(false)
                        ->helperText('Administrateur Maracanas : validation, matchs, inscriptions, équipes, organisateurs et signalements.'),
                ])
                ->action(fn (Action $action, array $data) => RunsAdminActions::run($action,
                    fn ($admin) => app(AdminAccountService::class)->create($admin, $data['name'], $data['email'], $data['password'], $data['admin_role']),
                    'Administrateur ajouté.')),
        ];
    }
}
