<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\DevicesRelationManager;
use App\Filament\Resources\Users\RelationManagers\OrganizedCompetitionsRelationManager;
use App\Filament\Resources\Users\RelationManagers\SanctionsRelationManager;
use App\Filament\Resources\Users\RelationManagers\SmsLogsRelationManager;
use App\Filament\Resources\Users\RelationManagers\TeamsRelationManager;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\User;
use BackedEnum;
use UnitEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Support des utilisateurs : recherche, fiche détaillée et actions (blocage, code secret, téléphones, numéro, SMS).
 * Pas de création ni de modification directe : chaque changement passe par une action tracée.
 */
class UserResource extends Resource
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $modelLabel = 'compte';

    protected static ?string $navigationLabel = 'Tous les comptes';

    protected static string|UnitEnum|null $navigationGroup = 'Comptes';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'phone', 'email'];
    }

    public static function infolist(Schema $schema): Schema
    {
        return UserInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getRelations(): array
    {
        return [
            SanctionsRelationManager::class,
            DevicesRelationManager::class,
            TeamsRelationManager::class,
            OrganizedCompetitionsRelationManager::class,
            SmsLogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'view'  => ViewUser::route('/{record}'),
        ];
    }
}
