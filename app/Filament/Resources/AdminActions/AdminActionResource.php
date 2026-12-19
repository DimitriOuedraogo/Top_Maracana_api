<?php

namespace App\Filament\Resources\AdminActions;

use App\Filament\Resources\AdminActions\Pages\ListAdminActions;
use App\Models\AdminAction;
use BackedEnum;
use UnitEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Journal des actions admin : lecture seule, jamais modifié ni supprimé depuis le tableau de bord */
class AdminActionResource extends Resource
{
    use \App\Filament\Support\PrincipalAdminOnly;

    protected static ?string $model = AdminAction::class;

    protected static string|BackedEnum|null $navigationIcon = 'mrc-historique';

    protected static ?string $modelLabel = 'action admin';

    protected static ?string $pluralModelLabel = 'Journal des actions';

    protected static ?string $navigationLabel = 'Journal des actions';

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 4;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('admin'))
            ->columns([
                TextColumn::make('created_at')->label('Date')->dateTime('d/m/Y H:i:s')->sortable(),
                TextColumn::make('admin.email')->label('Admin')->placeholder('Compte supprimé'),
                TextColumn::make('action')->label('Action')->badge()->formatStateUsing(fn (string $state) => AdminAction::LABELS[$state] ?? $state),
                TextColumn::make('subject_label')->label('Élément')->searchable(),
                TextColumn::make('details')->label('Détails')
                    ->state(fn (AdminAction $record) => collect($record->details ?? [])
                        ->map(fn ($value, $key) => "$key : " . (is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value)))
                        ->implode(' · '))
                    ->placeholder('—')->wrap(),
                TextColumn::make('ip')->label('IP')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('action')->label('Action')->options(AdminAction::LABELS),
                SelectFilter::make('admin_id')->label('Admin')
                    ->relationship('admin', 'email', fn ($query) => $query->where('role', 'admin')->whereNotNull('email')),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdminActions::route('/'),
        ];
    }
}
