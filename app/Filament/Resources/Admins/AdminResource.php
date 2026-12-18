<?php

namespace App\Filament\Resources\Admins;

use App\Filament\Resources\Admins\Pages\ListAdmins;
use App\Filament\Support\RunsAdminActions;
use App\Models\User;
use App\Services\Admin\AdminAccountService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Comptes admin : créés et gérés par l'administrateur principal. Lui-même apparaît dans la liste
 * mais n'est jamais modifiable ici (son e-mail est fixé par ADMIN_PRINCIPAL_EMAIL).
 */
class AdminResource extends Resource
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static ?string $model = User::class;

    protected static ?string $slug = 'administrateurs';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $modelLabel = 'administrateur';

    protected static ?string $pluralModelLabel = 'administrateurs';

    protected static ?string $navigationLabel = 'Administrateurs';

    protected static string|UnitEnum|null $navigationGroup = 'Comptes';

    protected static ?int $navigationSort = 8;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('role', 'admin');
    }

    public static function table(Table $table): Table
    {
        $accounts = app(AdminAccountService::class);
        $manageable = fn (User $record) => !$record->is(RunsAdminActions::admin())
            && mb_strtolower((string) $record->email) !== User::principalAdminEmail();

        return $table
            ->columns([
                TextColumn::make('name')->label('Nom')->weight('bold')->searchable(),
                TextColumn::make('email')->label('E-mail')->searchable(),
                TextColumn::make('admin_role')->label('Rôle')->badge()
                    ->state(fn (User $record) => $record->adminRoleLabel())
                    ->color(fn (User $record) => $record->isPrincipalAdmin() && User::principalAdminEmail() !== null ? 'success' : 'gray'),
                TextColumn::make('blocked_at')->label('État')->badge()
                    ->state(fn (User $record) => $record->isBlocked() ? 'Désactivé' : 'Actif')
                    ->color(fn (User $record) => $record->isBlocked() ? 'danger' : 'success'),
                TextColumn::make('created_at')->label('Créé le')->date('d/m/Y'),
            ])
            ->defaultSort('created_at')
            ->recordActions([
                Action::make('password')
                    ->label('Nouveau mot de passe')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->visible($manageable)
                    ->modalDescription('Communique-le à l\'admin de vive voix : il pourra le changer dans son profil.')
                    ->schema([self::passwordField()])
                    ->action(fn (Action $action, User $record, array $data) => RunsAdminActions::run($action,
                        fn ($admin) => $accounts->resetPassword($admin, $record, $data['password']), 'Mot de passe changé.')),

                Action::make('disable')
                    ->label('Désactiver')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->visible(fn (User $record) => $manageable($record) && !$record->isBlocked())
                    ->requiresConfirmation()
                    ->modalDescription('Il ne pourra plus se connecter au tableau de bord. Ses actions passées restent dans le journal.')
                    ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                        fn ($admin) => $accounts->disable($admin, $record), 'Administrateur désactivé.')),

                Action::make('enable')
                    ->label('Réactiver')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (User $record) => $manageable($record) && $record->isBlocked())
                    ->requiresConfirmation()
                    ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                        fn ($admin) => $accounts->enable($admin, $record), 'Administrateur réactivé.')),

                Action::make('delete')
                    ->label('Supprimer')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->visible($manageable)
                    ->requiresConfirmation()
                    ->modalHeading('Supprimer cet administrateur ?')
                    ->modalDescription('Son compte est supprimé définitivement. Ses décisions passées restent dans le journal, sans son nom.')
                    ->action(fn (Action $action, User $record) => RunsAdminActions::run($action,
                        fn ($admin) => $accounts->delete($admin, $record), 'Administrateur supprimé.')),
            ]);
    }

    public static function passwordField(): TextInput
    {
        $min = (int) config('admin.password_min_length');

        return TextInput::make('password')->label('Mot de passe')->password()->revealable()
            ->required()->minLength($min)->helperText("$min caractères minimum.");
    }

    public static function canCreate(): bool
    {
        return false; // création par l'action « Ajouter un administrateur » de la liste
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdmins::route('/'),
        ];
    }
}
